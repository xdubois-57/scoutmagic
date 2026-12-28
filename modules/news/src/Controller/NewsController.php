<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Controller;

use Core\Config\ScoutYearService;
use Core\Config\SettingService;
use Core\Creation\CreationClaim;
use Core\Creation\CreationGuard;
use Core\Creation\CreationOwner;
use Core\Creation\CreationToken;
use Core\Scheduler\CronHealth;
use Core\Exception\UserFacingMessage;
use Core\File\FileRepository;
use Core\File\UploadException;
use Core\File\UploadHandler;
use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Pdf\PosterPdfService;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\HumanCheck\HumanCheckChallenge;
use Core\Security\HumanCheck\HumanCheckService;
use Core\Security\Role;
use Core\Security\SessionStore;
use Core\Security\UserAccountRepository;
use Core\Service\DateInput;
use Core\View\SectionPickerHelper;
use Modules\Finance\Api\FinanceAccountInterface;
use Modules\News\Repository\Article;
use Modules\News\Repository\FormField;
use Modules\News\Repository\NewsForm;
use Modules\News\Service\ArticleDuplicator;
use Modules\News\Service\ArticleService;
use Modules\News\Service\BodyImageVariants;
use Modules\News\Service\FormService;
use Modules\News\Service\NewsException;
use Modules\News\Service\PublicationWording;
use Modules\News\Service\ResponseService;
use Modules\News\Service\SeoKeywordService;
use Modules\News\Service\TicketService;
use Modules\News\Task\PublishScheduledArticlesHandler;
use Modules\News\Task\SendPendingTicketsHandler;
use Twig\Environment;

class NewsController extends AbstractController
{
    /**
     * The two refusals this controller can hand a reader, in French:
     * an article whose visibility is above them, and somebody
     * else's article they may read but not manage.
     */
    private const NOT_VISIBLE_MESSAGE = "Cet article n'est pas visible avec votre compte.";
    private const NOT_THE_AUTHOR_MESSAGE = "Seul l'auteur de cet article, ou un chef d'unité, "
        . 'peut le modifier.';

    /**
     * What the editor's submit buttons ask for, besides saving (issue
     * #845) — the `intent` they post. Every one of them saves the
     * article first, through the same validation: a draft needs its
     * title, summary and cover like any other.
     */
    private const INTENT_SAVE = 'save';
    private const INTENT_PUBLISH = 'publish';
    private const INTENT_UNPUBLISH = 'unpublish';
    /** « Programmer… » and « Modifier l'heure »: with schedule_date and schedule_time. */
    private const INTENT_SCHEDULE = 'schedule';

    /**
     * Cards per page on /news and /news/manage — and so how many articles
     * the installed app holds offline (Offline\NewsOfflinePages, #883).
     */
    public const LIST_PER_PAGE = 30;

    /** @var string[] */
    private const IMAGE_ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /**
     * The most a picture may weigh at the server, cover and inserted images
     * alike: the same 10 Mo as the members' photos
     * (Core\Photo\PhotoIngestionService::MAX_SIZE_BYTES). Defensive, and
     * wider than the 5 Mo it replaces (issue #1357): the browser now
     * re-encodes a cover as a JPEG and checks the file it will send against
     * THIS number, which the editor hands it (`data-max-bytes`) rather than
     * repeating it. The POST refuses an excess anyway, script or not.
     */
    private const IMAGE_MAX_SIZE_BYTES = 10 * 1024 * 1024;

    /**
     * Core\Security\HumanCheck form key for a public form response — must
     * match FormController::HUMAN_CHECK_FORM_KEY (a signature made with
     * one is rejected against the other).
     */
    private const HUMAN_CHECK_FORM_KEY = 'news_form_response';

    /** Session key of the « Dupliquer » one-time tokens (issue #1775). */
    private const DUPLICATE_TOKENS_KEY = 'news_duplicate_tokens';

    /** How many of them a session keeps — a handful of open editors. */
    private const DUPLICATE_TOKENS_KEEP = 20;

    public function __construct(
        protected Environment $twig,
        private ArticleService $articleService,
        private FormService $formService,
        private ResponseService $responseService,
        private SeoKeywordService $seoKeywordService,
        private PosterPdfService $posterPdfService,
        private ScoutYearService $scoutYearService,
        private SettingService $settingService,
        private SchedulerService $schedulerService,
        private UserAccountRepository $userAccountRepository,
        private MemberService $memberService,
        private SectionService $sectionService,
        private UploadHandler $uploadHandler,
        private FileRepository $fileRepository,
        private string $storagePath,
        private JournalService $journalService,
        private TicketService $ticketService,
        private ?FinanceAccountInterface $financeAccount = null,
        private ?HumanCheckService $humanCheck = null,
        // Optional and trailing (same shape as MemberService's own optional
        // dependencies): without it, uploads are stored full-size only and
        // the templates' variant URLs simply 404 into a hidden image — the
        // composition root always wires it.
        private ?\Core\Photo\ImageVariantService $imageVariantService = null,
        /**
         * The buttons other modules add to the editor (ARCHITECTURE.md
         * §7.6) — the object, not a snapshot. Null: no buttons.
         */
        private ?\Modules\News\Service\ArticleActionRegistry $articleActions = null,
        /** « Dupliquer » (issue #1775). Null: the route answers 404. */
        private ?ArticleDuplicator $articleDuplicator = null,
        private CreationGuard $creations = new CreationGuard()
    ) {
    }

    /**
     * GET /news — public list (module spec §11.1).
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        // Clamp BEFORE fetching (count first, like the movements list):
        // an out-of-range ?page= must land on the last real page, never on
        // an empty result that renders as "no news".
        $page = max(1, (int) $request->getQuery('page', 1));
        // The list is role-aware: an anonymous visitor sees `public`
        // articles, a signed-in one also sees `identified` ones. The
        // route stays role_min: public — this narrows the CONTENT, and
        // /news/{id} re-checks the article itself (SECURITY.md §3).
        $role = Role::fromString(AuthSession::getRole());
        ['articles' => $articles, 'total' => $total] = $this->articleService->findPublicListPage(
            $role,
            self::LIST_PER_PAGE,
            0
        );
        $totalPages = max(1, (int) ceil($total / self::LIST_PER_PAGE));
        $page = min($page, $totalPages);
        if ($page > 1) {
            ['articles' => $articles] = $this->articleService->findPublicListPage(
                $role,
                self::LIST_PER_PAGE,
                ($page - 1) * self::LIST_PER_PAGE
            );
        }

        return $this->render('@news/list.html.twig', [
            'articles' => $this->buildListCards($articles),
            'manage' => false,
            'page' => $page,
            'total_pages' => $totalPages,
        ]);
    }

    /**
     * GET /news/manage — chief/admin management list (module spec §11.2).
     *
     * @param array<string, string> $params
     */
    public function manage(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $accountId = (int) AuthSession::getUserAccountId();

        $articles = $this->articleService->findManagerList($role, $accountId);

        // Manager filtering is per-role/author in PHP, so the rows are
        // all read — but the page is what bounds buildListCards()'s
        // per-card lookups (form badge, author name).
        $page = max(1, (int) $request->getQuery('page', 1));
        $totalPages = max(1, (int) ceil(count($articles) / self::LIST_PER_PAGE));
        $page = min($page, $totalPages);
        $pageArticles = array_slice($articles, ($page - 1) * self::LIST_PER_PAGE, self::LIST_PER_PAGE);

        return $this->render('@news/list.html.twig', [
            'articles' => $this->buildListCards($pageArticles, currentAccountId: $accountId),
            'manage' => true,
            'page' => $page,
            'total_pages' => $totalPages,
        ]);
    }

    /**
     * GET /news/create
     *
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params): Response
    {
        return $this->render('@news/editor.html.twig', $this->editorContext(null));
    }

    /**
     * POST /news/seo/generate-keywords — AJAX, "Générer avec l'IA" button
     * (module spec §11.5). Takes title/body directly rather than an
     * article id: the editor may hold unsaved changes, or be creating a
     * brand new article that has no id yet.
     *
     * @param array<string, string> $params
     */
    public function generateSeoKeywords(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        try {
            $keywords = $this->seoKeywordService->generateKeywords(
                (string) ($data['title'] ?? ''),
                (string) ($data['body_html'] ?? '')
            );
        } catch (NewsException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return $this->json(['success' => true, 'keywords' => $keywords]);
    }

    /**
     * POST /news/seo/generate-summary — AJAX, "Générer avec l'IA" button
     * next to the summary field (module usability review). Same
     * title/body-not-article-id shape as generateSeoKeywords() above, for
     * the same reason (unsaved editor state).
     *
     * @param array<string, string> $params
     */
    public function generateSummary(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        try {
            $summary = $this->seoKeywordService->generateSummary(
                (string) ($data['title'] ?? ''),
                (string) ($data['body_html'] ?? '')
            );
        } catch (NewsException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return $this->json(['success' => true, 'summary' => $summary]);
    }

    /**
     * POST /news/images/upload — AJAX, the inline rich-text toolbar's
     * image button (module usability review). The article's visibility is
     * not known yet at this point (mid-edit, possibly still unsaved), so
     * the image is stored at the provisional floor of whoever may write an
     * article — `chief`, this route's own floor, so the author still sees
     * it in the editor — and put on the floor of the article's text when
     * the article is saved (Service\BodyImageAccess, issue #1110). Until
     * then it is no anonymous visitor's to read.
     *
     * @param array<string, string> $params
     */
    public function uploadBodyImage(Request $request, array $params): Response
    {
        $csrf = (string) $request->getBody('_csrf_token', '');
        if (($guard = $this->guardCsrfJson($request, $csrf)) !== null) {
            return $guard;
        }

        $uploadedFile = $request->getFile('image');
        if ($uploadedFile === null) {
            return $this->json(['success' => false, 'error' => 'Aucun fichier envoyé.'], 400);
        }

        try {
            $fileId = $this->uploadHandler->handle(
                $uploadedFile,
                'news/images',
                self::IMAGE_ALLOWED_MIMES,
                self::IMAGE_MAX_SIZE_BYTES,
                \Modules\News\Service\BodyImageAccess::UNSAVED_ROLE_MIN,
                'news',
                AuthSession::getUserAccountId()
            );
        } catch (UploadException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        // The derivatives, as for the cover (#883): the text then carries
        // the 1024px `md` rendition — what the offline cache may store,
        // where the original never goes (SECURITY.md, public/sw.js) — and
        // not the multi-megabyte photograph. generate() never throws; an
        // image it could not render keeps its original address, which
        // still shows online.
        if ($this->imageVariantService !== null) {
            foreach (\Core\Photo\ImageVariantService::VARIANTS as $variant) {
                $this->imageVariantService->generate($fileId, $variant);
            }
        }

        return $this->json([
            'success' => true,
            'url' => \Core\File\FilePublicIds::urlFor($fileId, $this->hasMediumRendition($fileId) ? 'md' : null),
        ]);
    }

    /** Whether file $fileId has its `md` rendition on disk. */
    private function hasMediumRendition(int $fileId): bool
    {
        if ($this->imageVariantService === null) {
            return false;
        }
        $file = $this->fileRepository->findById($fileId);

        return $file !== null && $this->imageVariantService->resolvePath($file->relativePath, 'md') !== null;
    }

    /**
     * The text blocks of an article, their images pointed at the `md`
     * rendition where it exists — see Service\BodyImageVariants. On the
     * page and in the editor alike, so the next save stores the address
     * the page shows.
     *
     * @param FormField[] $fields
     * @return FormField[]
     */
    private function withMediumBodyImages(array $fields): array
    {
        $hasMedium = fn (int $fileId): bool => $this->hasMediumRendition($fileId);

        return array_map(
            static fn (FormField $field): FormField => $field->fieldType === FormField::TYPE_TEXT
                && $field->confirmationText !== null
                ? $field->withConfirmationText(BodyImageVariants::rewrite($field->confirmationText, $hasMedium))
                : $field,
            $fields
        );
    }

    /**
     * POST /news — create article (+ optional form), one combined request
     * (module spec §11.5: "Enregistrer... saves article + form definition
     * in one POST").
     *
     * @param array<string, string> $params
     */
    public function store(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/news/create')) !== null) {
            return $guard;
        }

        $created = function (int $articleId) use ($request): Response {
            if (self::asksToPublish($request)) {
                FlashMessage::set('warning', 'Enregistrez d\'abord, puis publiez.');
            }

            return $this->redirect('/news/' . $articleId . '/gerer');
        };

        // A double tap is one article (#2144).
        return $this->creations->once(
            'news.article',
            CreationOwner::account(AuthSession::getUserAccountId()),
            $request->getBody(CreationToken::FIELD),
            fn (CreationClaim $claim): Response => $this->createArticle($request, $claim, $created),
            $created,
            fn (): Response => $this->creationStillRunning('/news')
        );
    }

    /**
     * A creation only ever SAVES (issue #1357): the editor offers no
     * « Publier » nor « Programmer… » before the first save, and a request
     * that asks for one anyway — without JavaScript, or forged — gets its
     * draft and a sentence, never a publication. Nothing is judged about a
     * time asked for: nothing is scheduled.
     */
    private static function asksToPublish(Request $request): bool
    {
        return in_array(
            (string) $request->getBody('intent', self::INTENT_SAVE),
            [self::INTENT_PUBLISH, self::INTENT_SCHEDULE],
            true
        );
    }

    /**
     * @param callable(int): Response $created
     */
    private function createArticle(Request $request, CreationClaim $claim, callable $created): Response
    {
        $accountId = (int) AuthSession::getUserAccountId();
        $visibility = (string) $request->getBody('visibility', Article::VISIBILITY_PUBLIC);

        try {
            // Before anything is written: a refused field label must not
            // leave a new draft behind without its form (issue #1120).
            $this->formService->assertFieldLabels($this->extractFields($request));
            $imageFileId = $this->resolveUploadedImageFileId($request, $visibility, $accountId);

            // The article and its form together or not at all: the form can
            // still be refused (a price without a Finances category), and an
            // article left behind by that refusal would be one of two once
            // the page is corrected and sent again.
            $article = $this->articleService->atomically(
                function () use ($request, $visibility, $accountId, $imageFileId, $claim): Article {
                    $article = $this->articleService->create(
                        (string) $request->getBody('title', ''),
                        $visibility,
                        (bool) $request->getBody('is_indexed', false),
                        $this->nullableString($request->getBody('seo_keywords')),
                        $this->nullableString($request->getBody('seo_stop_date')),
                        $accountId,
                        (string) $request->getBody('summary', ''),
                        $imageFileId
                    );

                    // The form is no longer optional (usability review:
                    // "only the form, with by default a bloc de texte") —
                    // every article always gets one, saved together in this
                    // same POST.
                    $this->formService->save(
                        $article->id,
                        $this->extractFormSettings($request, $visibility),
                        $this->extractFields($request)
                    );
                    $claim->created($article->id);

                    return $article;
                }
            );
        } catch (NewsException $e) {
            return $this->render(
                '@news/editor.html.twig',
                $this->editorErrorContext(null, $request, $e->getMessage())
            )->setStatusCode(422);
        }

        $this->journalService->log(
            'news',
            'article_created',
            'info',
            "Article « {$article->title} » créé",
            ['article_id' => $article->id],
            $accountId
        );

        return $created($article->id);
    }

    /**
     * GET /news/{id}/gerer — in-controller: author or admin only.
     *
     * @param array<string, string> $params
     */
    public function edit(Request $request, array $params): Response
    {
        $article = $this->articleService->findById((int) $params['id']);
        if ($article === null) {
            return new Response('Not Found', 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        $accountId = (int) AuthSession::getUserAccountId();
        if (!$this->articleService->canEdit($article, $role, $accountId)) {
            return $this->forbidden(self::NOT_THE_AUTHOR_MESSAGE, $request);
        }

        // An imported article has no editor (D11): its page says why, and
        // every route that would change it refuses on its own below.
        if ($article->isImported()) {
            FlashMessage::set('warning', ArticleService::IMPORTED_READ_ONLY_MESSAGE);

            return $this->redirect('/news/' . $article->id);
        }

        $context = $this->editorContext($article);
        $context['preview'] = (string) $request->getQuery('tab', '') === 'preview';

        return $this->render('@news/editor.html.twig', $context);
    }

    /**
     * POST /news/{id}/dupliquer — « Dupliquer » (issue #1775): a new
     * draft built from this article and its form, then its editor.
     * In-controller: author or admin, as the editor itself; never an
     * imported article (D11).
     *
     * **One copy per click, whatever the browser sends.** The editor's
     * form carries a token issued for this article; it is spent here, in
     * the session reopened — and so locked — before it is read: a second
     * POST of the same token waits for the first, then finds the copy it
     * made and goes there instead of making another.
     *
     * @param array<string, string> $params
     */
    public function duplicate(Request $request, array $params): Response
    {
        $sourceId = (int) ($params['id'] ?? 0);
        $editor = '/news/' . $sourceId . '/gerer';
        if (($guard = $this->guardCsrf($request, $editor)) !== null) {
            return $guard;
        }

        $article = $this->articleService->findById($sourceId);
        if ($article === null) {
            return new Response('Not Found', 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        $accountId = (int) AuthSession::getUserAccountId();
        if (!$this->articleService->canEdit($article, $role, $accountId)) {
            return $this->forbidden(self::NOT_THE_AUTHOR_MESSAGE, $request);
        }
        if ($article->isImported()) {
            FlashMessage::set('warning', ArticleService::IMPORTED_READ_ONLY_MESSAGE);

            return $this->redirect('/news/' . $article->id);
        }
        if ($this->articleDuplicator === null) {
            return new Response('Not Found', 404);
        }

        SessionStore::ensureWritable();
        $token = (string) $request->getBody('duplicate_token', '');
        $tokens = self::duplicateTokens();
        if ($token === '' || !array_key_exists($token, $tokens) || $tokens[$token]['source'] !== $article->id) {
            FlashMessage::set('error', 'Cette page n\'était plus à jour : rien n\'a été dupliqué. Réessayez.');

            return $this->redirect($editor);
        }
        if ($tokens[$token]['copy'] !== null) {
            return $this->redirect('/news/' . $tokens[$token]['copy'] . '/gerer');
        }

        try {
            $duplication = $this->articleDuplicator->duplicate($article, $accountId, AuthSession::getEmail());
        } catch (NewsException $e) {
            FlashMessage::set('error', $e->getMessage());

            return $this->redirect($editor);
        }

        $copy = $duplication->copy;
        $tokens[$token]['copy'] = $copy->id;
        SessionStore::set(self::DUPLICATE_TOKENS_KEY, $tokens);

        $this->journalService->log(
            'news',
            'article_duplicated',
            'info',
            "Article « {$copy->title} » créé par duplication de « {$article->title} »",
            ['article_id' => $copy->id, 'source_id' => $article->id],
            $accountId
        );

        FlashMessage::set('warning', self::duplicateReviewMessage($duplication->financeLeftOut));

        return $this->redirect('/news/' . $copy->id . '/gerer');
    }

    /** What the copy's editor asks the person to check before publishing. */
    public static function duplicateReviewMessage(bool $financeLeftOut): string
    {
        $message = 'Copie créée en brouillon. Avant de la publier, vérifiez le titre, les dates '
            . '(ouverture, fermeture, évènement — laissées vides), les prix, les capacités et les années '
            . 'citées dans le texte.';
        if ($financeLeftOut) {
            $message .= ' Le compte ou la catégorie Finances de l\'original n\'a pas été repris (plus proposé '
                . 'ou incomplet) : choisissez-les à nouveau dans l\'onglet Paramètres.';
        }

        return $message;
    }

    /**
     * A token for the « Dupliquer » form of article $articleId, kept in
     * the session with the newest ones (DUPLICATE_TOKENS_KEEP).
     */
    private static function issueDuplicateToken(int $articleId): string
    {
        SessionStore::ensureWritable();
        $tokens = self::duplicateTokens();
        $token = bin2hex(random_bytes(16));
        $tokens[$token] = ['source' => $articleId, 'copy' => null];
        SessionStore::set(
            self::DUPLICATE_TOKENS_KEY,
            array_slice($tokens, -self::DUPLICATE_TOKENS_KEEP, null, true)
        );

        return $token;
    }

    /** @return array<string, array{source: int, copy: ?int}> */
    private static function duplicateTokens(): array
    {
        $stored = SessionStore::get(self::DUPLICATE_TOKENS_KEY, []);
        $tokens = [];
        foreach (is_array($stored) ? $stored : [] as $token => $entry) {
            if (is_string($token) && is_array($entry) && is_int($entry['source'] ?? null)) {
                $copy = $entry['copy'] ?? null;
                $tokens[$token] = ['source' => $entry['source'], 'copy' => is_int($copy) ? $copy : null];
            }
        }

        return $tokens;
    }

    /**
     * POST /news/{id} — update article (+ form). In-controller: author or admin only.
     *
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/news/' . (int) ($params['id'] ?? 0) . '/gerer')) !== null) {
            return $guard;
        }

        $article = $this->articleService->findById((int) $params['id']);
        if ($article === null) {
            return new Response('Not Found', 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        $accountId = (int) AuthSession::getUserAccountId();
        if (!$this->articleService->canEdit($article, $role, $accountId)) {
            return $this->forbidden(self::NOT_THE_AUTHOR_MESSAGE, $request);
        }

        // Refused before anything is read from the request, let alone
        // written (D11): an upload of a new cover would otherwise land in
        // `files` before the service refuses the save. Every intent goes
        // through here — saving, publishing, scheduling, back to draft.
        if ($article->isImported()) {
            return $this->forbidden(ArticleService::IMPORTED_READ_ONLY_MESSAGE, $request);
        }

        $visibility = (string) $request->getBody('visibility', Article::VISIBILITY_PUBLIC);

        $formSettings = $this->extractFormSettings($request, $visibility);
        // Read BEFORE the save, acted on after: this is the moment the
        // form starts issuing tickets, and only that direction. Lowering
        // the switch needs nothing — the tickets already issued stay
        // valid and stay scannable.
        $startsIssuingTickets = $this->formService->willStartIssuingTickets(
            $article->id,
            (bool) $formSettings['issues_ticket']
        );

        $intent = (string) $request->getBody('intent', self::INTENT_SAVE);

        try {
            // Before anything is written: a refused field label must not
            // leave the article updated and its form not (issue #1120) —
            // nor an answered « Membres » field changing kind (#1381).
            $this->formService->assertFieldLabels($this->extractFields($request));
            $this->formService->assertAnsweredMemberFieldsKeepTheirKind($article->id, $this->extractFields($request));
            $scheduleAt = $this->requestedScheduleMoment($request, $intent, $article);
            $imageFileId = $this->resolveUploadedImageFileId($request, $visibility, $accountId);

            $article = $this->articleService->update(
                $article->id,
                (string) $request->getBody('title', ''),
                $visibility,
                (bool) $request->getBody('is_indexed', false),
                $this->nullableString($request->getBody('seo_keywords')),
                $this->nullableString($request->getBody('seo_stop_date')),
                (string) $request->getBody('summary', ''),
                $imageFileId
            );

            $form = $this->formService->save($article->id, $formSettings, $this->extractFields($request));
        } catch (NewsException $e) {
            return $this->render(
                '@news/editor.html.twig',
                $this->editorErrorContext($article, $request, $e->getMessage())
            )->setStatusCode(422);
        }

        $this->journalService->log(
            'news',
            'article_updated',
            'info',
            "Article « {$article->title} » modifié",
            ['article_id' => $article->id],
            $accountId
        );

        if ($startsIssuingTickets) {
            $this->issueTicketsForExistingResponses($form, $accountId);
        }

        $this->applyIntentAfterSave($article, $intent, $accountId, $scheduleAt);
        $this->reportRecomputedCapacities($accountId);

        return $this->redirect('/news/' . $article->id . '/gerer');
    }

    /**
     * Journals each field whose cap this save set or changed, with the
     * total its existing answers already take, and says so when those
     * answers already exceed the cap (issue #1465). The answers stay; the
     * form simply takes no more for that field.
     *
     * After the intent is applied: the one flash message a page shows is
     * then this warning, joined to whatever the intent left there.
     */
    private function reportRecomputedCapacities(?int $accountId): void
    {
        $overruns = [];
        foreach ($this->formService->recomputedCapacities() as $field) {
            $this->journalService->log(
                'news',
                'form_field_capacity_recomputed',
                'info',
                'Places prises recalculées pour un champ dont la capacité a changé',
                [
                    'form_id' => $field['form_id'],
                    'field_id' => $field['field_id'],
                    'capacity_max' => $field['capacity_max'],
                    'capacity_used' => $field['capacity_used'],
                ],
                $accountId
            );
            if ($field['capacity_used'] > $field['capacity_max']) {
                $overruns[] = sprintf(
                    '« %s » : %s places déjà prises pour une capacité de %d',
                    $field['label'] ?? 'Champ sans libellé',
                    self::formatQuantity($field['capacity_used']),
                    $field['capacity_max']
                );
            }
        }
        if ($overruns === []) {
            return;
        }

        $warning = 'La capacité est déjà dépassée par les réponses existantes ('
            . implode(' ; ', $overruns)
            . '). Ces réponses sont conservées, mais le formulaire n\'en acceptera plus pour ce champ.';
        $pending = FlashMessage::peek();
        FlashMessage::set(
            $pending !== null && $pending['type'] === 'error' ? 'error' : 'warning',
            $pending !== null ? $pending['message'] . ' ' . $warning : $warning
        );
    }

    /** A quantity as a person writes it: no decimals when it is whole, a comma otherwise. */
    private static function formatQuantity(float $quantity): string
    {
        return floor($quantity) === $quantity
            ? (string) (int) $quantity
            : str_replace('.', ',', rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.'));
    }

    /**
     * DELETE /news/{id} — in-controller: author or admin only.
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $article = $this->articleService->findById((int) $params['id']);
        if ($article === null) {
            return $this->json(['success' => false, 'error' => 'Article introuvable.'], 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        $accountId = (int) AuthSession::getUserAccountId();
        if (!$this->articleService->canEdit($article, $role, $accountId)) {
            return $this->json(['success' => false, 'error' => 'Accès refusé.'], 403);
        }

        // Refused here first, and by the service again (D11).
        if ($article->isImported()) {
            return $this->json(['success' => false, 'error' => ArticleService::IMPORTED_READ_ONLY_MESSAGE], 409);
        }

        try {
            $deletion = $this->articleService->delete($article->id);
        } catch (NewsException $e) {
            // Not a draft (issue #845) — refused here whoever asks, the
            // editor not offering the button being only a convenience.
            return $this->json(['success' => false, 'error' => $e->getMessage()], 409);
        }

        $this->journalService->log(
            'news',
            'article_deleted',
            'info',
            "Article « {$article->title} » supprimé",
            [
                'article_id' => $article->id,
                'responses_deleted' => $deletion->responsesDeleted,
                'receivables_deleted' => $deletion->receivablesDeleted,
                'files_deleted' => $deletion->filesDeleted,
            ],
            $accountId
        );

        return $this->json(['success' => true]);
    }

    /**
     * GET /news/{id}/poster — streams the A4 poster PDF.
     *
     * @param array<string, string> $params
     */
    public function poster(Request $request, array $params): Response
    {
        $article = $this->articleService->findById((int) $params['id']);
        if ($article === null || $article->shortUrlCode === null) {
            return new Response('Not Found', 404);
        }

        // Same visibility gate as show(): the poster carries the article's
        // title, its summary and a QR code to its short URL, so without this
        // a chief blocked from an admin-visibility article at /news/{id}
        // could still read all three straight out of the PDF.
        if (!$this->articleService->canView($article, Role::fromString(AuthSession::getRole()))) {
            return $this->forbidden(self::NOT_VISIBLE_MESSAGE, $request);
        }

        $baseUrl = rtrim((string) ($this->settingService->get('base_url') ?: ''), '/');
        $qrUrl = $baseUrl . '/s/' . $article->shortUrlCode;
        $shortName = (string) ($this->settingService->get('short_name') ?: '');

        // The poster body uses the mandatory one-sentence summary (module
        // usability review), not the full article body — consistent with
        // the list card and social-share description, and short enough
        // that Core\Pdf\PosterPdfService's own truncation never kicks in.
        $pdf = $this->posterPdfService->generate(
            $article->title,
            (string) $article->summary,
            $qrUrl,
            $shortName,
            $this->buildImageDataUri(
                $article->imageFileId
            )
        );
        $slug = preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($article->title)) ?? 'article';

        return (new Response($pdf))
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="affiche-' . trim($slug, '-') . '.pdf"')
            ->setHeader('Content-Length', (string) strlen($pdf));
    }

    /**
     * GET /news/{id} — public detail page + inline form (module spec
     * §11.3/§11.4). Visibility is an in-controller check (route role_min
     * is public).
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $article = $this->articleService->findById((int) $params['id']);
        if ($article === null) {
            return new Response('Not Found', 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        $isLive = $this->articleService->isLive($article);

        // The visibility first, whatever the state: a reader who could not
        // see this article once published must not learn, from the page
        // below, that it exists or when it will be out.
        if (!$this->articleService->canView($article, $role)) {
            // A shareable article answers the caller its preview rather
            // than a bare 403 — see renderSocialPreview() — but only once
            // it is online: nothing of it is shown before. Everything
            // else is refused as before.
            return $isLive && $this->articleService->isSociallyShareable($article)
                ? $this->renderSocialPreview($article)
                : $this->forbidden(self::NOT_VISIBLE_MESSAGE, $request);
        }

        // Before publication (issue #845), only those who manage the news
        // may open the page — a « Lien direct » article included: holding
        // the address is not enough yet. Everybody else allowed to read it
        // once out is told it is not online yet, and shown nothing of it.
        if (!$isLive && !ArticleService::managesNews($role)) {
            return $this->renderNotOnline($article);
        }

        $form = $this->formService->findByArticleId($article->id);
        $fields = $this->withMediumBodyImages(
            $this->withDefaultTextField($form !== null ? $this->formService->getFields($form->id) : [], $article)
        );
        $hasRealInput = $this->hasRealInputField($fields);
        $scoutYearId = $this->scoutYearService->getCurrentYear()['id'];
        $accountId = AuthSession::getUserAccountId();
        $email = AuthSession::getEmail();

        $alreadyResponded = false;
        $memberOptions = [];
        if ($form !== null) {
            $memberOptions = $form->access === NewsForm::ACCESS_IDENTIFIED
                ? $this->responseService->resolveMemberOptions($email, $scoutYearId)
                : [];
            if ($form->responseLimit === NewsForm::RESPONSE_LIMIT_ONE_PER_MEMBER) {
                $alreadyResponded = $this->responseService->hasAlreadyRespondedForAllMembers(
                    $form,
                    array_keys($memberOptions)
                );
            } else {
                $alreadyResponded = $this->responseService->hasAlreadyResponded($form, $accountId, null);
            }
        }

        // No author once their account has been erased (RGPD, chantier
        // #1672): the article stays the unit's, signed by nobody.
        $author = $article->createdBy !== null ? $this->userAccountRepository->findById($article->createdBy) : null;

        return $this->render('@news/detail.html.twig', [
            'article' => $article,
            // Not online: the page a manager reads before publishing — a
            // banner says so, the form takes no response, and nothing
            // about it is offered to a crawler (issue #845).
            'is_live' => $isLive,
            'state' => $this->articleService->state($article),
            'scheduled_for' => $article->publishedAt !== null
                ? PublicationWording::longDateTime($article->publishedAt)
                : '',
            // No editor for an imported article (D11), so no way into one.
            'can_edit' => !$article->isImported() && $this->articleService->canEdit(
                $article,
                $role,
                (int) AuthSession::getUserAccountId()
            ),
            'breadcrumb_current' => $article->title,
            // An imported article's author is whoever ran the import, not
            // whoever wrote it on the old site: the page names nobody.
            'author_name' => $article->isImported() ? null : ($author->firstName ?? $author?->email),
            ...$this->importedContext($article, $fields),
            'form' => $form,
            'fields' => $this->fieldsForTemplate($fields, $memberOptions),
            'has_real_input' => $hasRealInput,
            'form_availability' => $form?->availability() ?? NewsForm::AVAILABILITY_FORCE_CLOSED,
            'already_responded' => $alreadyResponded,
            'requires_login' => $form !== null && $form->access === NewsForm::ACCESS_IDENTIFIED && $accountId === null,
            'requires_member_selector' => $form !== null
                && $form->responseLimit === NewsForm::RESPONSE_LIMIT_ONE_PER_MEMBER,
            'payment_available' => $form !== null
                && $this->responseService->isPaymentAvailable()
                && $form->hasPaymentDestination()
                && $this->hasPricedField($fields),
            'contact_email_default' => $email ?? '',
            'member_options' => $memberOptions,
            'csrf_token' => CsrfGuard::generateToken(),
            'human_check' => $this->humanCheckChallenge(),
            // Social sharing (Facebook/Instagram/etc. — module usability
            // review), shared with the preview page below.
            ...$this->socialMetaContext($article),
        ]);
    }

    /**
     * The preview a shareable article shows a caller who may not read it
     * — in practice a « Membres connectés » article fetched without a
     * session, by the crawler rendering a link posted to a group of
     * animateurs or by anyone who follows that link.
     *
     * **It answers 200, and it has to.** A crawler does not read a 403's
     * body, so meta tags behind one reach nobody: emitting them while
     * show() still refused the page would have shipped the whole cost of
     * the preview decision (issue #211) — a public cover image on every
     * members-only article — and none of its effect. The 403 stays for
     * everything isSociallyShareable() leaves out.
     *
     * It carries exactly what that decision made public: the title, the
     * one-sentence summary and the cover image, plus the way in. Never
     * the body, the form, the author, or anything else the page shows a
     * member — views/preview.html.twig says the same, next to the markup.
     */
    /**
     * What anybody but a manager is shown of an article that is not online
     * yet (issue #845): that it is not, and — for a scheduled one — when it
     * will be. Nothing of the article itself: no title, no summary, no
     * image. It is what scanning the QR code of a poster printed in advance
     * shows.
     *
     * A 404 with that body, so nothing indexes it and nothing previews it.
     */
    private function renderNotOnline(Article $article): Response
    {
        $scheduledFor = $this->articleService->state($article) === Article::STATE_SCHEDULED
            && $article->publishedAt !== null
            ? PublicationWording::longDateTime($article->publishedAt)
            : '';

        return $this->render('@news/not_online.html.twig', [
            'scheduled_for' => $scheduledFor,
        ])->setStatusCode(404);
    }

    /**
     * The read-only half of an imported article's page (D11, maquette
     * « Marques Importé » — Actualités): the date it was imported, who may
     * read it, and the labels of its form's questions, shown closed with
     * the mention that no response was brought over.
     *
     * @param FormField[] $fields
     * @return array{is_imported: bool, imported_on: string, audience_line: string, imported_questions: list<string>}
     */
    private function importedContext(Article $article, array $fields): array
    {
        if (!$article->isImported()) {
            return ['is_imported' => false, 'imported_on' => '', 'audience_line' => '', 'imported_questions' => []];
        }

        $questions = [];
        foreach ($fields as $field) {
            if (!$field->isNonInput() && $field->label !== null && $field->label !== '') {
                $questions[] = $field->label;
            }
        }

        return [
            'is_imported' => true,
            'imported_on' => (string) $article->importedAt,
            'audience_line' => self::visibleTo(PublicationWording::audience($article->visibility)),
            'imported_questions' => $questions,
        ];
    }

    /** « Visible des membres connectés », « Visible de tout le monde ». */
    private static function visibleTo(string $audience): string
    {
        return str_starts_with($audience, 'les ')
            ? 'Visible des ' . substr($audience, 4)
            : 'Visible de ' . $audience;
    }

    private function renderSocialPreview(Article $article): Response
    {
        return $this->render('@news/preview.html.twig', [
            'article' => $article,
            'breadcrumb_current' => $article->title,
            ...$this->socialMetaContext($article),
        ]);
    }

    /**
     * The og:/twitter: half of a render context, built once for the two
     * templates that emit those tags (detail and preview, through
     * views/partials/_social_meta.html.twig). One builder because the
     * two must agree: a crawler that follows og:url from the preview
     * has to land on the page the full article would have named.
     *
     * Absolute URLs are mandatory — those tags are read by an external
     * crawler, not by the browser, so a relative /files/{id} would never
     * resolve for it. The share target is always the short URL: a
     * visitor may have shared either form, and a crawler re-fetching
     * og:url gets redirected the same way from both.
     *
     * @return array{social_preview: bool, og_url: string, og_image_url: ?string}
     */
    private function socialMetaContext(Article $article): array
    {
        $coverUrl = $article->imageFileId !== null
            ? \Core\File\FilePublicIds::urlFor($article->imageFileId)
            : '';
        $baseUrl = rtrim((string) ($this->settingService->get('base_url') ?: ''), '/');

        return [
            // Never for an article that is not online (issue #845): the
            // page a manager reads before publishing is no link anybody
            // should be previewing yet.
            'social_preview' => $this->articleService->isLive($article)
                && $this->articleService->isSociallyShareable($article),
            'og_url' => $article->shortUrlCode !== null
                ? $baseUrl . '/s/' . $article->shortUrlCode
                : $baseUrl . '/news/' . $article->id,
            // No opaque address yet (issue #1109): no image, rather than
            // the site's own root offered as one.
            'og_image_url' => $coverUrl !== '' ? $baseUrl . $coverUrl : null,
        ];
    }

    /**
     * Core\Security\HumanCheck: no challenge needed for an identified
     * session (HumanCheckService::verify() short-circuits it regardless —
     * see the service's own docblock), so nothing is generated in that
     * case.
     */
    private function humanCheckChallenge(): ?HumanCheckChallenge
    {
        if ($this->humanCheck === null || AuthSession::isAuthenticated()) {
            return null;
        }

        return $this->humanCheck->generateChallenge(self::HUMAN_CHECK_FORM_KEY);
    }

    /**
     * @param Article[] $articles
     * @return array<int, array<string, mixed>>
     */
    private function buildListCards(array $articles, ?int $currentAccountId = null): array
    {
        return array_map(function (Article $article) use ($currentAccountId) {
            $form = $this->formService->findByArticleId($article->id);
            $author = $currentAccountId !== null && $article->createdBy !== null
                ? $this->userAccountRepository->findById($article->createdBy)
                : null;

            $state = $this->articleService->state($article);

            return [
                'article' => $article,
                'state' => $state,
                // The publication date, or a draft's creation date — the
                // one the list also sorts on (issue #845).
                'date' => $article->displayDate(),
                // No day of the week: this one lives in the list's badge, in
                // a narrow column (#1359). The long form stays everywhere else.
                'scheduled_label' => $state === Article::STATE_SCHEDULED && $article->publishedAt !== null
                    ? PublicationWording::scheduledBadgeLabel($article->publishedAt)
                    : '',
                // Single-line summary (module usability review) — the
                // mandatory one-sentence Article::$summary, never the old
                // stripped-body excerpt, so the list never shows leftover
                // multi-paragraph formatting.
                'excerpt' => $article->summary,
                'form_badge' => $this->listFormBadge($form),
                'can_edit' => $currentAccountId !== null && !$article->isImported(),
                'is_imported' => $article->isImported(),
                // An imported article names no author: its account is the
                // one who ran the import, not who wrote it.
                'author_name' => $article->isImported() ? null : ($author->firstName ?? $author?->email),
            ];
        }, $articles);
    }

    /**
     * The form badge of a list card: « open » or « closed » only for a form
     * a reader can actually answer, null for everything else (#1377).
     *
     * Every article owns a form row — its blocks of text live there — so
     * the row's existence says nothing. What counts is the question the
     * detail page also asks, hasRealInputField(): at least one field that
     * collects an answer. An imported article is no exception: its form is
     * closed for good and usually holds nothing but the article's text, so
     * it gets « closed » only when there were questions.
     */
    private function listFormBadge(?NewsForm $form): ?string
    {
        if ($form === null || !$this->hasRealInputField($this->formService->getFields($form->id))) {
            return null;
        }

        return $form->isOpen() ? 'open' : 'closed';
    }

    /**
     * @return array<string, mixed>
     */
    private function editorContext(?Article $article): array
    {
        $form = $article !== null ? $this->formService->findByArticleId($article->id) : null;
        $fields = $this->withMediumBodyImages(
            $this->withDefaultTextField($form !== null ? $this->formService->getFields($form->id) : [], $article)
        );

        $financeAccounts = $this->financeAccount?->getConfiguredAccounts() ?? [];

        $scoutYearId = $this->scoutYearService->getCurrentYear()['id'];
        $memberOptions = $form !== null && $form->access === NewsForm::ACCESS_IDENTIFIED
            ? $this->responseService->resolveMemberOptions(AuthSession::getEmail(), $scoutYearId)
            : [];

        return [
            'article' => $article,
            // The cover's size limit, for the page to hand to the browser
            // and to say in its help (issue #1357): one number, written here.
            'image_max_bytes' => self::IMAGE_MAX_SIZE_BYTES,
            // The daily digest of a form's responses is due at an INSTANT;
            // under the poor man's cron it goes out at the occasion of a
            // visit instead (issue #248). partials/_form_settings.html.twig
            // says so, beside the digest address itself.
            'cron_detected' => CronHealth::detectedForConfigScreen($this->settingService),
            // A NEW form's digest address starts at the signed-in
            // author's, which is where the digest used to go and is the
            // address they would otherwise type (issue #738). It is a
            // default and nothing more: once the form exists the field is
            // its own, and changing the article's author never moves it.
            'digest_email_value' => $form !== null
                ? ($form->digestEmail ?? '')
                : (AuthSession::getEmail() ?? ''),
            // Only meaningful for edit/update (a real article, whose title
            // is worth showing in the trail) — create/store pass $article
            // as null, so this falls back to the route's static
            // breadcrumb.label ("Nouvel article") via Twig's default()
            // filter, same as MemberController's pattern for a dynamic title.
            'breadcrumb_current' => $article?->title,
            'title_value' => $article->title ?? '',
            'summary_value' => $article->summary ?? '',
            'visibility_value' => $article->visibility ?? Article::VISIBILITY_PUBLIC,
            'is_indexed_value' => $article->isIndexed ?? false,
            'seo_keywords_value' => $article->seoKeywords ?? '',
            // Same "usability review" default as opens_at/closes_at below:
            // 6 months out rather than blank (forever-indexed, easy to forget).
            'seo_stop_date_value' => $article->seoStopDate ?? (new \DateTimeImmutable('+6 months'))->format('Y-m-d'),
            'form' => $form,
            'fields' => $fields,
            'preview_fields' => $this->fieldsForPreview($fields, $memberOptions),
            'preview_contact_email' => AuthSession::getEmail() ?? '',
            'field_types' => FormField::TYPES,
            'seo_ai_available' => $this->seoKeywordService->isAvailable(),
            'finance_available' => $this->financeAccount !== null,
            'finance_accounts' => $financeAccounts,
            'finance_categories' => $this->financeAccount?->getCategories() ?? [],
            'form_id' => $form?->id,
            'issues_ticket' => $form !== null && $form->issuesTicket,
            // The one field on this form that cannot be corrected after
            // the fact: an ICS already in somebody's calendar. Shown
            // while the author can still decide, never as a refusal.
            'ics_already_sent' => $article !== null
                && $form !== null
                && $form->issuesTicket
                && $form->hasEventDetails()
                && $this->formService->hasResponses($form->id),
            // The nav rail's last tab, pushed to the far end because it
            // leaves the module. Null hides it — see
            // FormService::receivablesLinkFor().
            'finance_link' => $this->formService->receivablesLinkFor(
                $form,
                $this->financeAccount !== null,
                Role::fromString(AuthSession::getRole())
            ),
            // Only used when the form doesn't already have its own saved
            // finance_account_id (new form) — the section of the current
            // user's highest-role linked member, same resolution as the
            // SectionPicker component (ARCHITECTURE.md §8.8).
            'default_finance_account_id' => $form === null ? $this->resolveDefaultFinanceAccountId($scoutYearId) : null,
            // Usability review defaults for a brand-new form: open
            // immediately (today) and close 6 months later, rather than
            // leaving both blank (forever-open, easy to forget about).
            // A form that exists shows what it holds, empty included: a
            // duplicated article's dates are left empty on purpose
            // (issue #1775), and a default shown here would be saved.
            'default_opens_at' => $form !== null
                ? ($form->opensAt ?? '')
                : (new \DateTimeImmutable())->format('Y-m-d'),
            'default_closes_at' => $form !== null
                ? ($form->closesAt ?? '')
                : (new \DateTimeImmutable('+6 months'))->format('Y-m-d'),
            // « Dupliquer » (issue #1775): the one-time token its form
            // carries, for a saved article only.
            'duplicate_token' => $article !== null && !$article->isImported()
                ? self::issueDuplicateToken($article->id)
                : null,
            ...$this->publicationContext($article, $form),
            'short_url' => $article?->shortUrlCode !== null
                ? rtrim((string) ($this->settingService->get('base_url') ?: ''), '/') . '/s/' . $article->shortUrlCode
                : null,
            'csrf_token' => CsrfGuard::generateToken(),
        ];
    }

    /**
     * The editor's half of issue #845: which state the article is in,
     * which buttons that state offers, and what each of them asks before
     * doing anything.
     *
     * A new article is a draft that does not exist yet — the same buttons,
     * minus « Supprimer ».
     *
     * The buttons other modules add (« Partager ») are offered only once
     * the article is online: a draft or a scheduled article is not shared
     * anywhere yet, and the sentence that replaces them says when it will
     * be possible.
     *
     * @return array<string, mixed>
     */
    private function publicationContext(?Article $article, ?NewsForm $form): array
    {
        $state = $article !== null ? $this->articleService->state($article) : Article::STATE_DRAFT;
        $isLive = $state === Article::STATE_PUBLISHED;
        $actions = $article !== null ? ($this->articleActions?->collect($article->id) ?? []) : [];
        $scheduledAt = $state === Article::STATE_SCHEDULED ? DateInput::fromStorage($article?->publishedAt) : null;

        return [
            'state' => $state,
            'is_live' => $isLive,
            'article_actions' => $isLive ? $actions : [],
            'article_notes' => $isLive ? ($this->articleActions?->notes($article->id) ?? []) : [],
            'share_pending_note' => !$isLive && $actions !== []
                ? 'Le partage sur les médias sociaux sera disponible une fois l\'actualité '
                    . ($state === Article::STATE_SCHEDULED ? 'en ligne.' : 'publiée.')
                : '',
            'published_on' => $isLive && $article->publishedAt !== null
                ? PublicationWording::dayMonthYear($article->publishedAt)
                : '',
            'audience' => PublicationWording::audience($article->visibility ?? Article::VISIBILITY_PUBLIC),
            'publish_questions' => PublicationWording::publishQuestions($article?->publishedAt),
            // Part 2: only a draft never online is scheduled — a
            // republication keeps its first date — and a scheduled one
            // has its time changed until it is out.
            // None before the first save (issue #1357): nothing exists yet to
            // schedule — the editor then says to save the draft first.
            'can_schedule' => $article !== null
                && ($state === Article::STATE_SCHEDULED
                    || ($state === Article::STATE_DRAFT && $article->publishedAt === null)),
            'scheduled_for' => $state === Article::STATE_SCHEDULED
                ? PublicationWording::longDateTime((string) $article?->publishedAt)
                : '',
            'schedule_messages' => PublicationWording::scheduleMessages(),
            // What the dialog opens on: the time already set, or
            // tomorrow at 8:00.
            'schedule_date' => ($scheduledAt ?? new \DateTimeImmutable('tomorrow'))->format('Y-m-d'),
            'schedule_time' => $scheduledAt !== null ? $scheduledAt->format('H:i') : '08:00',
            'unpublish_question' => $article !== null
                ? PublicationWording::unpublishQuestion(
                    $article->title,
                    $form !== null ? $this->formService->countResponses($form->id) : 0,
                    $article->publishedAt
                )
                : '',
        ];
    }

    /**
     * Applies what the button that was pressed asked for, once the article
     * is saved — and journals it, since a publication is what makes an
     * article reach people.
     *
     * A scheduling also arms the author's notice for its time
     * (Task\PublishScheduledArticlesHandler); any other change of
     * publication withdraws it — a manual publication is not announced.
     */
    private function applyIntent(
        Article $article,
        string $intent,
        int $accountId,
        ?\DateTimeImmutable $scheduleAt = null
    ): void {
        if ($intent === self::INTENT_SCHEDULE && $scheduleAt !== null) {
            $article = $this->articleService->schedule($article->id, $scheduleAt);
            $this->armPublicationNotice($article);
            $this->journalService->log(
                'news',
                'article_scheduled',
                'info',
                "Article « {$article->title} » programmé pour le "
                    . PublicationWording::longDateTime((string) $article->publishedAt),
                ['article_id' => $article->id, 'published_at' => $article->publishedAt],
                $accountId
            );
            return;
        }

        if ($intent === self::INTENT_PUBLISH) {
            $article = $this->articleService->publish($article->id);
            $this->withdrawPublicationNotice($article->id);
            $this->journalService->log(
                'news',
                'article_published',
                'info',
                "Article « {$article->title} » publié",
                ['article_id' => $article->id],
                $accountId
            );
            return;
        }

        if ($intent === self::INTENT_UNPUBLISH) {
            $article = $this->articleService->unpublish($article->id);
            $this->withdrawPublicationNotice($article->id);
            $this->journalService->log(
                'news',
                'article_unpublished',
                'info',
                "Article « {$article->title} » repassé en brouillon",
                ['article_id' => $article->id],
                $accountId
            );
        }
    }

    /**
     * applyIntent() once the article is saved. A scheduled time can pass
     * between requestedScheduleMoment()'s check and schedule()'s own — a
     * time picked for 10:01 and sent at 10:00:59 — and the refusal then
     * comes AFTER the save. The article exists by now, so it is told on
     * its own management page, never by the create form again, which
     * would invite a second copy.
     */
    private function applyIntentAfterSave(
        Article $article,
        string $intent,
        int $accountId,
        ?\DateTimeImmutable $scheduleAt
    ): void {
        try {
            $this->applyIntent($article, $intent, $accountId, $scheduleAt);
        } catch (NewsException $e) {
            FlashMessage::set('error', $e->getMessage());
        }
    }

    /**
     * The moment a scheduling asks for, checked BEFORE anything is saved:
     * a refused time must not leave the article half-changed behind the
     * error. ArticleService::schedule() checks the same again.
     */
    private function requestedScheduleMoment(Request $request, string $intent, ?Article $article): ?\DateTimeImmutable
    {
        if ($intent !== self::INTENT_SCHEDULE) {
            return null;
        }

        $at = ArticleService::readScheduleMoment(
            (string) $request->getBody('schedule_date', ''),
            (string) $request->getBody('schedule_time', '')
        );
        if ($at === null) {
            throw new NewsException('Choisissez une date et une heure de publication.');
        }
        if ($at <= new \DateTimeImmutable()) {
            throw new NewsException('Cette heure est déjà passée : choisissez un moment à venir.');
        }
        if ($article !== null && $this->articleService->state($article) === Article::STATE_PUBLISHED) {
            throw new NewsException('Cette actualité est déjà en ligne.');
        }
        if ($article !== null && $article->status === Article::STATUS_DRAFT && $article->publishedAt !== null) {
            throw new NewsException(
                'Cette actualité a déjà été en ligne : publiez-la, elle garde sa date de publication.'
            );
        }

        return $at;
    }

    /** One run, at the article's time — moved, not added, when the time changes. */
    private function armPublicationNotice(Article $article): void
    {
        $runAt = DateInput::fromStorage($article->publishedAt);
        if ($runAt === null) {
            return;
        }

        $reference = PublishScheduledArticlesHandler::referenceFor($article->id);
        $this->schedulerService->cancelPending('news', PublishScheduledArticlesHandler::TASK_KEY, $reference);
        $this->schedulerService->schedule(
            'news',
            PublishScheduledArticlesHandler::TASK_KEY,
            $runAt,
            ['article_id' => $article->id],
            $reference
        );
    }

    private function withdrawPublicationNotice(int $articleId): void
    {
        $this->schedulerService->cancelPending(
            'news',
            PublishScheduledArticlesHandler::TASK_KEY,
            PublishScheduledArticlesHandler::referenceFor($articleId)
        );
    }

    /**
     * Re-renders the editor with the submitted values preserved (module
     * usability review: a validation error on a plain HTML form POST must
     * never just dump raw JSON — the author would lose everything they
     * typed).
     *
     * @return array<string, mixed>
     */
    private function editorErrorContext(?Article $article, Request $request, string $error): array
    {
        $context = $this->editorContext($article);

        $context['title_value'] = (string) $request->getBody('title', '');
        $context['summary_value'] = (string) $request->getBody('summary', '');
        $context['visibility_value'] = (string) $request->getBody('visibility', Article::VISIBILITY_PUBLIC);
        $context['is_indexed_value'] = (bool) $request->getBody('is_indexed', false);
        $context['seo_keywords_value'] = (string) $request->getBody('seo_keywords', '');
        $context['seo_stop_date_value'] = (string) $request->getBody('seo_stop_date', '');
        // The address they typed, right or wrong: a refused address is the
        // one case where this field's own validation is what sent us here,
        // and re-rendering the creator's default would quietly discard
        // what they wrote and hide the mistake (issue #738).
        $context['digest_email_value'] = (string) $request->getBody('form_digest_email', '');
        $context['submit_error'] = $error;
        // A file chosen for the cover does not survive the round trip: no
        // browser fills a file input back in. The editor says so beside
        // the picture (issue #1783), rather than letting the author
        // believe the image is still there and post the form without it.
        $uploadedImage = $request->getFile('image');
        $context['image_reselect'] = is_array($uploadedImage)
            && ((string) ($uploadedImage['name'] ?? '') !== '' || !empty($uploadedImage['tmp_name']));

        // Preserve the field list the author had just built (module
        // usability review) — without this, a validation error on an
        // unrelated field (e.g. the mandatory summary/image) would wipe
        // every form field they'd already added. The form is no longer
        // optional, so this now always applies (not just when a "has_form"
        // checkbox was ticked).
        $context['fields_override'] = $this->extractFields($request);

        // The form's own settings, as submitted (issue #1140). The template
        // reads them off the SAVED form — which is, for a new article, no
        // form at all — so without this every refusal sent the author back
        // to the stored values or the defaults: tickets switched off, dates
        // reset, the Finances choice gone. The saved form is left alone for
        // everything that is about what exists (its id, whether responses
        // came in, the ICS already sent); only what the author is editing
        // is replaced.
        $settings = $this->extractFormSettings($request, $context['visibility_value']);
        $saved = $context['form'] instanceof NewsForm ? $context['form'] : null;
        $context['form_settings'] = new NewsForm(
            $saved->id ?? 0,
            $saved->newsArticleId ?? ($article->id ?? 0),
            $settings['access'],
            $settings['response_limit'],
            $settings['opens_at'],
            $settings['closes_at'],
            $settings['is_force_closed'],
            $settings['response_role_min'],
            $settings['digest_email'],
            $settings['issues_ticket'],
            $settings['event_date'],
            $settings['event_location'],
            $saved->lastDigestSentAt ?? null,
            $settings['finance_account_id'],
            $saved->createdAt ?? '',
            $settings['finance_category_id']
        );
        // Those two dates are not read off the form but off these
        // defaults, which stand in for an unset value: a date the author
        // cleared has to come back cleared, not as today.
        $context['default_opens_at'] = $settings['opens_at'] ?? '';
        $context['default_closes_at'] = $settings['closes_at'] ?? '';

        return $context;
    }

    /**
     * Handles the article image upload (module addendum: mandatory
     * featured image). Returns null when no new file was submitted this
     * request — Repository\ArticleRepository::update() then keeps
     * whatever image was already set.
     */
    private function resolveUploadedImageFileId(Request $request, string $visibility, int $accountId): ?int
    {
        $uploadedFile = $request->getFile('image');
        if ($uploadedFile === null || empty($uploadedFile['tmp_name'])) {
            return null;
        }

        // The mapping lives in the service, which is also what re-syncs
        // this file when the article's visibility changes later
        // (Service\ArticleService::coverImageRoleMin(), schema.sql):
        // the article's own floor, except for a socially shareable one,
        // whose cover has to be fetchable by the crawler that renders
        // its og:image.
        $roleMin = ArticleService::coverImageRoleMin($visibility);

        try {
            $fileId = $this->uploadHandler->handle(
                $uploadedFile,
                'news/images',
                self::IMAGE_ALLOWED_MIMES,
                self::IMAGE_MAX_SIZE_BYTES,
                $roleMin,
                'news',
                $accountId
            );

            // Same generate-at-upload pipeline as the core photo contexts
            // (Core\Http\Controller\UploadController): the list/home cards
            // render the 192px thumb and the detail page the 1024px md
            // rendition instead of the full multi-megabyte original.
            // generate() never throws — a derivative that couldn't be
            // produced must not fail the upload.
            if ($this->imageVariantService !== null) {
                foreach (\Core\Photo\ImageVariantService::VARIANTS as $variant) {
                    $this->imageVariantService->generate($fileId, $variant);
                }
            }

            return $fileId;
        } catch (UploadException $e) {
            // Same reasoning as Gallery\Service\MediaService::store(): the
            // upload handler's own sentence is worth keeping, but only
            // because Core\File\UploadException claims it is fit for a
            // visitor — the helper is what checks that claim.
            throw new NewsException(
                UserFacingMessage::from(
                    $e,
                    "L'image n'a pas pu être envoyée — vérifiez son format et sa taille, puis réessayez."
                ),
                0,
                $e
            );
        }
    }

    /**
     * News images are always stored unencrypted (Core\File\UploadHandler
     * never sets the `encrypted` flag) — a plain file_get_contents is
     * enough, no need for Core\File\EncryptedFileStorageService here.
     * Returns null (poster renders without an image) whenever anything is
     * missing, rather than failing the whole PDF over a stale file row.
     */
    private function buildImageDataUri(?int $imageFileId): ?string
    {
        if ($imageFileId === null) {
            return null;
        }

        $file = $this->fileRepository->findById($imageFileId);
        if ($file === null) {
            return null;
        }

        $path = $this->storagePath . '/' . $file->relativePath;
        if (!is_file($path)) {
            return null;
        }

        $bytes = file_get_contents($path);
        if ($bytes === false) {
            return null;
        }

        return 'data:' . $file->mimeType . ';base64,' . base64_encode($bytes);
    }

    private function resolveDefaultFinanceAccountId(int $scoutYearId): ?int
    {
        if ($this->financeAccount === null) {
            return null;
        }

        $email = AuthSession::getEmail();
        if ($email === null) {
            return null;
        }

        $linkedMembers = $this->memberService->getLinkedMembers($email, $scoutYearId);
        $sections = $this->sectionService->getAllWithBranches();
        $sectionId = SectionPickerHelper::resolveDefault(null, $linkedMembers, $sections);
        return $sectionId !== null ? $this->financeAccount->getDefaultAccountForSection($sectionId) : null;
    }

    /**
     * The form is always present now, and its first field is always a
     * pinned "bloc de texte" (usability review: "there must always be a
     * bloc de texte on top, it cannot be deleted or moved") — no separate
     * article body editor. Whenever the field list is empty, or its first
     * field isn't type 'text' (a brand-new article, or one saved before
     * this change), a draft text field is synthesized and prepended so the
     * editor/public page always has at least the article's content to
     * show. id=0 marks it as never-saved (same convention JS already uses
     * for id=null on a freshly-added field — 0 is falsy in JS too, so
     * every existing "is this saved?" check keeps working unmodified); the
     * moment it's actually saved it gets a real id and this never re-fires
     * for that article again.
     *
     * @param FormField[] $fields
     * @return FormField[]
     */
    private function withDefaultTextField(array $fields, ?Article $article): array
    {
        if ($fields !== [] && $fields[0]->fieldType === FormField::TYPE_TEXT) {
            return $fields;
        }

        $legacyBodyHtml = $fields === [] && $article !== null ? $this->articleService->getBodyHtml($article->id) : '';

        $draft = new FormField(
            id: 0,
            formId: 0,
            sortOrder: 0,
            fieldType: FormField::TYPE_TEXT,
            label: null,
            isRequired: false,
            optionsSource: null,
            optionsManual: null,
            capacityMax: null,
            pricePerUnit: null,
            confirmationText: $legacyBodyHtml !== '' ? $legacyBodyHtml : null
        );

        return array_merge([$draft], $fields);
    }

    /**
     * Whether at least one field actually collects an answer — gates
     * whether the submission mechanics (open/closed state, contact email,
     * submit button on the public page; scheduling/access/payment/etc. in
     * the editor) make any sense to show at all.
     *
     * @param FormField[] $fields
     */
    private function hasRealInputField(array $fields): bool
    {
        foreach ($fields as $field) {
            if (!$field->isNonInput()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Preview tab (module spec §11.7): capacity indicators show the FULL
     * max (nobody has actually responded in preview), not the live
     * remaining count.
     *
     * @param FormField[] $fields
     * @param array<int, \Modules\News\Service\MemberOption> $memberOptions
     * @return array<int, array<string, mixed>>
     */
    private function fieldsForPreview(array $fields, array $memberOptions): array
    {
        return array_map(
            fn(FormField $field) => [
                'field' => $field,
                'options' => $this->responseService->optionsFor($field, $memberOptions),
                'remaining_capacity' => $field->capacityMax,
            ],
            $fields
        );
    }

    /**
     * There is no standalone "Accès au formulaire" setting anymore
     * (usability review) — it's derived from the article's own visibility:
     * public/direct_link pages are reachable by anyone anyway, so the form
     * itself requires no login either; chief/admin visibility already
     * requires being logged in just to see the page, so the form is
     * effectively "identified" there too.
     *
     * @return array{
     *     access: string,
     *     response_limit: string,
     *     opens_at: ?string,
     *     closes_at: ?string,
     *     is_force_closed: bool,
     *     response_role_min: string,
     *     digest_email: ?string,
     *     finance_account_id: ?int,
     *     finance_category_id: ?int,
     *     issues_ticket: bool,
     *     event_date: ?string,
     *     event_location: ?string
     * }
     */
    private function extractFormSettings(Request $request, string $visibility): array
    {
        $access = in_array($visibility, [Article::VISIBILITY_PUBLIC, Article::VISIBILITY_DIRECT_LINK], true)
            ? NewsForm::ACCESS_PUBLIC
            : NewsForm::ACCESS_IDENTIFIED;

        return [
            'access' => $access,
            'response_limit' => (string) $request->getBody('form_response_limit', NewsForm::RESPONSE_LIMIT_UNLIMITED),
            'opens_at' => $this->nullableString($request->getBody('form_opens_at')),
            'closes_at' => $this->nullableString($request->getBody('form_closes_at')),
            'is_force_closed' => (bool) $request->getBody('form_is_force_closed', false),
            // Never below what the article's visibility demands (#1933).
            'response_role_min' => ArticleService::responseRoleMinFor(
                $visibility,
                (string) $request->getBody('form_response_role_min', 'chief')
            ),
            'digest_email' => $this->nullableString($request->getBody('form_digest_email')),
            'finance_account_id' => $this->resolveFormFinanceAccountId($request),
            'finance_category_id' => $this->resolveFormFinanceCategoryId($request),
            'issues_ticket' => (bool) $request->getBody('form_issues_ticket', false),
            'event_date' => $this->nullableString($request->getBody('form_event_date')),
            'event_location' => $this->nullableString($request->getBody('form_event_location')),
        ];
    }

    /**
     * The catch-up that raising a form's ticketing switch owes the people
     * who registered before it.
     *
     * **Two halves, deliberately split.** The references are a handful of
     * UPDATEs and are written here, synchronously, so the door screen
     * accepts those tickets the moment the switch is flipped. The
     * e-mails are one SMTP round trip per family — a hundred of them on a
     * popular evening — so they go to the scheduler, which is also what
     * keeps one bounce from losing the rest of the batch.
     *
     * The scheduled run is handed the exact rows that just got a
     * reference. Anyone answering the form between now and then already
     * receives their ticket inside their ordinary confirmation, and
     * re-deriving the batch from « every response » would post them a
     * second one.
     */
    private function issueTicketsForExistingResponses(NewsForm $form, ?int $accountId): void
    {
        $issued = $this->ticketService->backfillForForm($form->id);
        if ($issued === []) {
            return;
        }

        $this->schedulerService->schedule(
            'news',
            SendPendingTicketsHandler::TASK_KEY,
            new \DateTimeImmutable(),
            ['form_id' => $form->id, 'response_ids' => array_map(static fn ($r) => $r->id, $issued)],
            SendPendingTicketsHandler::referenceFor($form->id),
            $accountId
        );

        $this->journalService->log(
            'news',
            'tickets_backfilled',
            'info',
            'Billets générés pour les réponses déjà enregistrées d\'un formulaire',
            ['form_id' => $form->id, 'count' => count($issued)],
            $accountId
        );
    }

    /**
     * The submitted finance account, validated against the very list the
     * form's own picker is built from (finance_accounts in edit()).
     *
     * Without this the id was stored verbatim and later drove
     * Service\ResponseService's createReceivable(), so an author could bind
     * a form's payments to any account id at all — including a draft or
     * archived one the picker never offered. Unknown ids fall back to null
     * ("no payment") rather than raising: the field is optional, and a
     * silently-dropped account is safer than a receivable booked somewhere
     * nobody chose.
     */
    private function resolveFormFinanceAccountId(Request $request): ?int
    {
        $raw = $request->getBody('form_finance_account_id');
        if ($raw === null || $raw === '') {
            return null;
        }

        $accountId = (int) $raw;
        foreach ($this->financeAccount?->getConfiguredAccounts() ?? [] as $account) {
            if ($account['id'] === $accountId) {
                return $accountId;
            }
        }

        return null;
    }

    /**
     * The submitted Finance category, held to the list the picker offers
     * (FinanceAccountInterface::getCategories()) for the same reason as the
     * account above. Unknown ids read as « none », which FormService then
     * refuses for a form that names an account (issue #838).
     */
    private function resolveFormFinanceCategoryId(Request $request): ?int
    {
        $raw = $request->getBody('form_finance_category_id');
        if ($raw === null || $raw === '') {
            return null;
        }

        $categoryId = (int) $raw;
        foreach ($this->financeAccount?->getCategories() ?? [] as $category) {
            if ($category['id'] === $categoryId) {
                return $categoryId;
            }
        }

        return null;
    }

    /**
     * @return array<
     *     int,
     *     array{
     *         id: ?int,
     *         field_type: string,
     *         label: ?string,
     *         is_required: bool,
     *         options_source: ?string,
     *         options_manual: ?string,
     *         capacity_max: ?int,
     *         price_per_unit: ?float,
     *         confirmation_text: ?string
     *     }
     * >
     */
    private function extractFields(Request $request): array
    {
        $raw = json_decode((string) $request->getBody('fields_json', '[]'), true);
        if (!is_array($raw)) {
            return [];
        }

        return array_map(
            fn(array $f) => [
                'id' => isset($f['id']) ? (int) $f['id'] : null,
                'field_type' => (string) ($f['field_type'] ?? ''),
                'label' => isset($f['label']) && $f['label'] !== '' ? (string) $f['label'] : null,
                'is_required' => (bool) ($f['is_required'] ?? false),
                'options_source' => isset($f['options_source']) && $f['options_source'] !== ''
                    ? (string) $f['options_source']
                    : null,
                'options_manual' => isset($f['options_manual']) && $f['options_manual'] !== ''
                    ? (string) $f['options_manual']
                    : null,
                'capacity_max' => isset($f['capacity_max']) && $f['capacity_max'] !== ''
                    ? (int) $f['capacity_max']
                    : null,
                'price_per_unit' => isset($f['price_per_unit'])
                    && $f['price_per_unit'] !== '' ? (float) $f['price_per_unit'] : null,
                'confirmation_text' => isset($f['confirmation_text']) && $f['confirmation_text'] !== ''
                    ? (string) $f['confirmation_text']
                    : null,
            ],
            $raw
        );
    }

    /**
     * @param FormField[] $fields
     * @param array<int, \Modules\News\Service\MemberOption> $memberOptions
     * @return array<int, array<string, mixed>>
     */
    private function fieldsForTemplate(array $fields, array $memberOptions): array
    {
        return array_map(function (FormField $field) use ($memberOptions) {
            return [
                'field' => $field,
                'options' => $this->responseService->optionsFor($field, $memberOptions),
                'remaining_capacity' => $this->responseService->remainingCapacity($field),
            ];
        }, $fields);
    }

    /**
     * @param FormField[] $fields
     */
    private function hasPricedField(array $fields): bool
    {
        foreach ($fields as $field) {
            if ($field->isPriced()) {
                return true;
            }
        }
        return false;
    }

    private function nullableString(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

}
