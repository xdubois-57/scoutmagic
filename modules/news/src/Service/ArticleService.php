<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Service;

use Core\File\AttachedFileRemover;
use Core\File\FileRepository;
use Core\Module\HomeNewsProvider;
use Core\Security\Role;
use Core\Service\DateInput;
use Core\Url\ShortUrlService;
use Core\View\EditableContentService;
use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\News\File\NewsCoverOwnershipChecker;
use Modules\News\Repository\Article;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Repository\FormRepository;
use Modules\News\Repository\FormResponseRepository;
use Modules\News\Repository\NewsForm;

class ArticleService implements HomeNewsProvider
{
    /**
     * The refusal every change to an imported article gets (D11), from
     * this service, Service\FormService and Service\ResponseService alike,
     * and from the controllers that check first so as to write nothing.
     */
    public const IMPORTED_READ_ONLY_MESSAGE = 'Cette actualité vient de l\'ancien site : c\'est un élément '
        . 'historique en lecture seule, qui ne peut être ni modifié, ni publié, ni repassé en brouillon, '
        . 'ni supprimé.';

    /** The refusal of a response to, or a change of a response to, an imported article's form. */
    public const IMPORTED_FORM_MESSAGE = 'Ce formulaire vient de l\'ancien site : il est fermé et n\'accepte '
        . 'aucune réponse.';

    public function __construct(
        private ArticleRepository $articleRepository,
        private FormRepository $formRepository,
        private EditableContentService $editableContentService,
        private ShortUrlService $shortUrlService,
        private FileRepository $fileRepository,
        private ?ExpectedReceivableInterface $expectedReceivable = null,
        private ?AttachedFileRemover $fileRemover = null,
        private ?BodyImageAccess $bodyImages = null,
        private ?FormResponseRepository $responseRepository = null
    ) {
    }

    public static function bodyContentKey(int $articleId): string
    {
        return 'news_body_' . $articleId;
    }

    public function findById(int $id): ?Article
    {
        return $this->articleRepository->findById($id);
    }

    /**
     * « Is it online? » — the one answer to that question in PHP (issue
     * #845); Repository\ArticleRepository::liveCondition() is the same
     * test in SQL. Online means published and dated now or earlier, so an
     * article programmed for later becomes online at its time with nothing
     * having to flip it.
     */
    public function isLive(Article $article, ?\DateTimeImmutable $now = null): bool
    {
        return self::isOnline($article, $now);
    }

    /**
     * isLive(), for a caller that holds the repository but not this
     * service (Service\ScanService) — the same single test, not a copy.
     */
    public static function isOnline(Article $article, ?\DateTimeImmutable $now = null): bool
    {
        if ($article->status !== Article::STATUS_PUBLISHED || $article->publishedAt === null) {
            return false;
        }

        $publishedAt = self::readDate($article->publishedAt);

        return $publishedAt !== null && $publishedAt <= ($now ?? new \DateTimeImmutable());
    }

    /**
     * The state an article is shown in: Article::STATE_DRAFT,
     * STATE_SCHEDULED or STATE_PUBLISHED — read from the two stored
     * values, never stored itself.
     */
    public function state(Article $article, ?\DateTimeImmutable $now = null): string
    {
        if ($article->status !== Article::STATUS_PUBLISHED) {
            return Article::STATE_DRAFT;
        }

        return $this->isLive($article, $now) ? Article::STATE_PUBLISHED : Article::STATE_SCHEDULED;
    }

    /**
     * Whether $role may open /news/{id}: the visibility gate (canView())
     * AND, for an article that is not online, managing the news — the
     * `chief` floor of the editing routes. Holding the address is not
     * enough before publication, a « Lien direct » article included.
     */
    public function canRead(Article $article, Role $role, ?\DateTimeImmutable $now = null): bool
    {
        if (!$this->canView($article, $role)) {
            return false;
        }

        return $this->isLive($article, $now) || self::managesNews($role);
    }

    /**
     * Whether $role is one of « ceux qui gèrent les actualités »: the
     * `chief` floor every editing route of this module carries
     * (module.json). One spelling, used by the page, the form refusal and
     * the cover's ownership checker alike.
     */
    public static function managesNews(Role $role): bool
    {
        return $role->hasAccess(Role::CHIEF);
    }

    /**
     * Puts the article online now — or keeps the publication date it was
     * first given, if it already had one in the past (a republication
     * after a return to draft keeps its date). An article still scheduled
     * for later is brought forward to now: that is « Publier maintenant ».
     */
    public function publish(int $id, ?\DateTimeImmutable $now = null): Article
    {
        $article = $this->requireArticle($id);
        self::assertNotImported($article);
        $now ??= new \DateTimeImmutable();
        $publishedAt = self::readDate($article->publishedAt);

        $date = ($publishedAt === null || $publishedAt > $now) ? $now : $publishedAt;
        $this->articleRepository->setPublication($id, Article::STATUS_PUBLISHED, $date->format('Y-m-d H:i:s'));

        return $this->requireArticle($id);
    }

    /**
     * Programs the article to go online at $at (issue #845, part 2) — the
     * date it will show from then on. Only a draft that has never been
     * online may be scheduled (a republication keeps its first date), and
     * a scheduled article may have its time changed until it is online.
     *
     * Raises the author's notice: Task\PublishScheduledArticlesHandler
     * tells them when the article is out. Nothing else waits for the
     * time — the lists, the page and the cover read the date themselves.
     */
    public function schedule(int $id, \DateTimeImmutable $at, ?\DateTimeImmutable $now = null): Article
    {
        $article = $this->requireArticle($id);
        self::assertNotImported($article);
        $now ??= new \DateTimeImmutable();

        $state = $this->state($article, $now);
        if ($state === Article::STATE_PUBLISHED) {
            throw new NewsException('Cette actualité est déjà en ligne.');
        }
        if ($state === Article::STATE_DRAFT && $article->publishedAt !== null) {
            throw new NewsException(
                'Cette actualité a déjà été en ligne : publiez-la, elle garde sa date de publication.'
            );
        }
        if ($at <= $now) {
            throw new NewsException('Cette heure est déjà passée : choisissez un moment à venir.');
        }

        $this->articleRepository->setPublication(
            $id,
            Article::STATUS_PUBLISHED,
            $at->format('Y-m-d H:i:00'),
            announce: true
        );

        return $this->requireArticle($id);
    }

    /**
     * The moment the « Programmer » dialog sends: a date and a time, to the
     * minute. Null when either is missing or is not a real one.
     */
    public static function readScheduleMoment(string $date, string $time): ?\DateTimeImmutable
    {
        return DateInput::parse('!Y-m-d H:i', trim($date) . ' ' . trim($time));
    }

    /**
     * Takes the article off the site until it is published again.
     * Nothing attached to it is touched: its form's responses, their
     * receivables and their tickets stay as they are — the form only
     * stops accepting new ones (Controller\FormController).
     *
     * The publication date of an article that has been online is kept, so
     * a republication shows the same date. One that was only scheduled,
     * and never online, loses its future date: it was never published.
     */
    public function unpublish(int $id, ?\DateTimeImmutable $now = null): Article
    {
        $article = $this->requireArticle($id);
        self::assertNotImported($article);
        $now ??= new \DateTimeImmutable();
        $publishedAt = self::readDate($article->publishedAt);

        $keep = $publishedAt !== null && $publishedAt <= $now ? $article->publishedAt : null;
        $this->articleRepository->setPublication($id, Article::STATUS_DRAFT, $keep);

        return $this->requireArticle($id);
    }

    public function getBodyHtml(int $articleId): string
    {
        return $this->editableContentService->get(self::bodyContentKey($articleId), '') ?? '';
    }

    /**
     * The visibilities a reader at $role may be shown in a LIST — the
     * public list and the homepage column alike, which is why both go
     * through this one method rather than each spelling out their own
     * set and drifting apart.
     *
     * `public` for an anonymous visitor, `public` + `identified` once
     * signed in. Never `chief`/`admin` (they have the manager view) and
     * never `direct_link`, which means "listed nowhere" no matter who is
     * asking — it is not a rung of the ladder.
     *
     * @return string[]
     */
    public function listableVisibilities(Role $role): array
    {
        $visibilities = [Article::VISIBILITY_PUBLIC];
        if ($role->hasAccess(Role::IDENTIFIED)) {
            $visibilities[] = Article::VISIBILITY_IDENTIFIED;
        }

        return $visibilities;
    }

    /**
     * The /news list, as $role may see it.
     *
     * @return Article[]
     */
    public function findPublicList(Role $role): array
    {
        return $this->articleRepository->findByVisibilities($this->listableVisibilities($role));
    }

    /**
     * One page of the list plus its total — /news paginates in SQL so a
     * decade of articles costs the same as its first month.
     *
     * @return array{articles: Article[], total: int}
     */
    public function findPublicListPage(Role $role, int $limit, int $offset): array
    {
        $visibilities = $this->listableVisibilities($role);

        return [
            'articles' => $this->articleRepository->findByVisibilitiesPage($visibilities, $limit, $offset),
            'total' => $this->articleRepository->countByVisibilities($visibilities),
        ];
    }

    /**
     * Core\Module\HomeNewsProvider — homepage news column, same
     * role-awareness as the list above: an `identified` article the
     * reader may open has to be reachable from somewhere.
     *
     * @return array<int, array{id: int, title: string, summary: ?string, image_url: ?string, created_at: string}>
     */
    public function getLatestVisibleArticles(int $limit, string $role): array
    {
        $visibilities = $this->listableVisibilities(Role::fromString($role));

        return array_map(
            fn(Article $article) => [
                'id' => $article->id,
                'title' => $article->title,
                'summary' => $article->summary,
                // The 192px thumb, not the original: the homepage card renders
                // this in a 56px box, and originals can weigh several MB.
                'image_url' => $article->imageFileId !== null
                    ? \Core\File\FilePublicIds::urlFor($article->imageFileId, 'thumb')
                    : null,
                // The key keeps its name (Core\Module\HomeNewsProvider's
                // contract); the date it carries is the publication date,
                // the one every list shows since issue #845.
                'created_at' => $article->displayDate(),
            ],
            $this->articleRepository->findLatestByVisibilities($visibilities, $limit)
        );
    }

    /**
     * Chief/admin management list: every article the given role can see
     * (public + identified + chief, plus admin if the role is admin+),
     * plus any direct_link article the current account itself authored.
     *
     * @return Article[]
     */
    public function findManagerList(Role $role, int $currentAccountId): array
    {
        $visibilities = [Article::VISIBILITY_PUBLIC, Article::VISIBILITY_IDENTIFIED, Article::VISIBILITY_CHIEF];
        if ($role->hasAccess(Role::ADMIN)) {
            $visibilities[] = Article::VISIBILITY_ADMIN;
        }

        return $this->articleRepository->findForManager($visibilities, $currentAccountId);
    }

    /**
     * Whether $role may view the article at /news/{id} — visibility gate,
     * independent of the form's own access gate (module spec §10: the
     * effective form access is the INTERSECTION of both).
     */
    public function canView(Article $article, Role $role): bool
    {
        return self::visibleTo($article, $role);
    }

    /**
     * Whether $role may read the responses to $form, the form of $article:
     * the article's visibility gate AND the form's own reading floor
     * (issue #1933). The floor alone defaults to `chief` whatever the
     * article, so an animateur refused an article reserved to the Staff
     * d'U still read its responses, their export, the e-mail draft to the
     * respondents and the door screen. Every one of those reads asks this,
     * never the floor alone: the visibility gate applies to every
     * representation of an article (SECURITY.md § News articles).
     */
    public static function mayReadResponses(Article $article, NewsForm $form, Role $role): bool
    {
        return self::visibleTo($article, $role)
            && $role->hasAccess(Role::fromString($form->responseRoleMin));
    }

    /**
     * The reading floor a form is saved with, never below what the
     * article's visibility already demands (issue #1933): `admin` for an
     * article reserved to the Staff d'U, at least `chief` for one reserved
     * to the animateurs. mayReadResponses() refuses a lower floor anyway;
     * raising it at the save keeps the stored rule saying what is applied,
     * including on a screen that only reads the floor.
     */
    public static function responseRoleMinFor(string $visibility, string $requested): string
    {
        $floor = match ($visibility) {
            Article::VISIBILITY_ADMIN => Role::ADMIN,
            Article::VISIBILITY_CHIEF => Role::CHIEF,
            default => null,
        };
        if ($floor === null || Role::fromString($requested)->hasAccess($floor)) {
            return $requested;
        }

        return $floor->value;
    }

    private static function visibleTo(Article $article, Role $role): bool
    {
        return match ($article->visibility) {
            // direct_link is "unlisted", never a rung of the ladder:
            // holding the address IS the permission.
            Article::VISIBILITY_PUBLIC, Article::VISIBILITY_DIRECT_LINK => true,
            Article::VISIBILITY_IDENTIFIED => $role->hasAccess(Role::IDENTIFIED),
            Article::VISIBILITY_CHIEF => $role->hasAccess(Role::CHIEF),
            Article::VISIBILITY_ADMIN => $role->hasAccess(Role::ADMIN),
            default => false,
        };
    }

    /**
     * Whether this article's title, summary and cover image may be
     * exposed as og:/twitter: metadata.
     *
     * The set is Repository\Article::SOCIALLY_SHAREABLE_VISIBILITIES,
     * where the trade-off is written down: `identified` is in, because
     * the crawler rendering the preview of a link posted to a group of
     * animateurs never signs in, and a preview it cannot build is a
     * bare URL. `chief` and `admin` are out. Decided server-side,
     * before rendering, never by hiding markup the response already
     * carries.
     */
    public function isSociallyShareable(Article $article): bool
    {
        return in_array($article->visibility, Article::SOCIALLY_SHAREABLE_VISIBILITIES, true);
    }

    /**
     * The `files.role_min` an article's COVER image carries — the one
     * place this mapping exists, called both by
     * Controller\NewsController when a new cover is uploaded and by
     * update() below when an existing one has to be re-synced.
     *
     * It follows the article's own visibility, with one deliberate
     * exception: a socially shareable article's cover is `public`
     * whatever its visibility, because the og:image URL is fetched by a
     * crawler with no session and an image that 403s is a preview with
     * a hole in it. That is the whole of the `identified` decision
     * (issue #211) — see SOCIALLY_SHAREABLE_VISIBILITIES for what it
     * costs.
     *
     * The images inserted in the text follow the text's floor, with no
     * social exception (Service\BodyImageAccess::bodyImageRoleMin(),
     * issue #1110): a crawler is shown the cover, never the body.
     */
    public static function coverImageRoleMin(string $visibility): string
    {
        if (in_array($visibility, Article::SOCIALLY_SHAREABLE_VISIBILITIES, true)) {
            return 'public';
        }

        return match ($visibility) {
            Article::VISIBILITY_CHIEF => 'chief',
            Article::VISIBILITY_ADMIN => 'admin',
            // The column is an ENUM of five values and the three
            // shareable ones returned above, so nothing reaches this arm
            // but a visibility that drifted. It closes rather than opens:
            // a cover nobody can read is a smaller accident than one
            // everybody can, and the same posture as the guard's own
            // "no role_min, no access".
            default => 'admin',
        };
    }

    public function canEdit(Article $article, Role $role, int $currentAccountId): bool
    {
        return $role->hasAccess(Role::ADMIN) || $article->createdBy === $currentAccountId;
    }

    /**
     * Runs $work in one transaction: what it writes stays whole or leaves
     * nothing (issue #2144).
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function atomically(callable $work): mixed
    {
        return $this->articleRepository->atomically($work);
    }

    /**
     * $imageFileId is mandatory on create (module addendum) — validated
     * here rather than only relying on the HTML5 `required` file input,
     * since a server-side check is the only one that actually matters.
     */
    public function create(
        string $title,
        string $visibility,
        bool $isIndexed,
        ?string $seoKeywords,
        ?string $seoStopDate,
        int $createdBy,
        string $summary,
        ?int $imageFileId
    ): Article {
        $this->assertValidVisibility($visibility);
        $this->assertValidSummary($summary);
        if ($imageFileId === null) {
            throw new NewsException('Une image est obligatoire pour l\'article.');
        }
        [
            $isIndexed,
            $seoKeywords,
            $seoStopDate
        ] = $this->enforceSeoRules($visibility, $isIndexed, $seoKeywords, $seoStopDate);

        $id = $this->articleRepository->create(
            $title,
            $visibility,
            $isIndexed,
            $seoKeywords,
            $seoStopDate,
            $createdBy,
            $summary,
            $imageFileId
        );

        $code = $this->shortUrlService->createShortUrl('/news/' . $id, $createdBy);
        $this->articleRepository->setShortUrlCode($id, $code);
        $this->syncCoverImageAccess($imageFileId, $visibility, $id);

        return $this->articleRepository->findById($id);
    }

    /**
     * $imageFileId = null means "keep the existing image" (see
     * Repository\ArticleRepository::update()) — the editor only uploads a
     * new file when the author actually replaces the picture.
     */
    public function update(
        int $id,
        string $title,
        string $visibility,
        bool $isIndexed,
        ?string $seoKeywords,
        ?string $seoStopDate,
        string $summary,
        ?int $imageFileId
    ): Article {
        $existing = $this->articleRepository->findById($id);
        if ($existing !== null) {
            self::assertNotImported($existing);
        }
        $this->assertValidVisibility($visibility);
        $this->assertValidSummary($summary);
        if ($imageFileId === null && ($existing === null || $existing->imageFileId === null)) {
            throw new NewsException('Une image est obligatoire pour l\'article.');
        }
        [
            $isIndexed,
            $seoKeywords,
            $seoStopDate
        ] = $this->enforceSeoRules($visibility, $isIndexed, $seoKeywords, $seoStopDate);

        $this->articleRepository->update(
            $id,
            $title,
            $visibility,
            $isIndexed,
            $seoKeywords,
            $seoStopDate,
            $summary,
            $imageFileId
        );

        $updated = $this->articleRepository->findById($id);
        $this->syncCoverImageAccess($updated?->imageFileId, $visibility, $id);

        // A replaced cover is not shown any more by anything (#1505): its
        // row is already gone from the article, so only the file is left.
        $replaced = $existing?->imageFileId;
        if ($replaced !== null && $imageFileId !== null && $replaced !== $imageFileId
            && $this->bodyImages?->isReclaimableCover($replaced, $id) === true
        ) {
            $this->removeStoredFiles([$replaced]);
        }

        return $updated;
    }

    /**
     * Puts the cover image's `files.role_min` back on coverImageRoleMin()
     * — from create() and update() both, so the invariant belongs to the
     * service rather than to whoever happened to upload the file.
     *
     * update() is the one that matters. A new cover is uploaded with the
     * right floor already (Controller\NewsController::
     * resolveUploadedImageFileId()), but an author who only changes the
     * VISIBILITY uploads nothing at all — and until this existed, the old
     * file kept the floor of the old visibility, indefinitely. Both
     * directions were wrong: an article moved from public to `chief` left
     * its cover readable by anyone holding the URL, and one moved the
     * other way left a cover that 403s inside a page anybody may read.
     *
     * A no-op UPDATE when the id matches no row, which is what a caller
     * passing an image id from outside `files` gets.
     *
     * **The cover also belongs to its article** (issue #845): its owner is
     * set to the article, and File\NewsCoverOwnershipChecker refuses it
     * while the article is not online, except to whoever manages the
     * news. That decision is taken at every request for the image — never
     * by a task — so a scheduled article's cover opens at the very minute
     * the article does, and closes again on a return to draft, with
     * nothing to flip. `role_min` above stays the visibility's floor, in
     * every state. An article saved before this existed has no owner on
     * its cover and needs none — it is online; its next save, which is
     * the only way it can stop being so, sets it.
     */
    private function syncCoverImageAccess(?int $imageFileId, string $visibility, int $articleId): void
    {
        if ($imageFileId === null) {
            return;
        }

        $this->fileRepository->updateRoleMin($imageFileId, self::coverImageRoleMin($visibility));
        $this->fileRepository->updateOwner($imageFileId, NewsCoverOwnershipChecker::OWNER_TYPE, $articleId);
    }

    /**
     * Deletes the article and (via ON DELETE CASCADE in schema.sql) its
     * form, fields, responses and response values. Finance receivables
     * have no FK back to news (optional-dependency table, see schema.sql
     * doc comment) so they're explicitly cleaned up first when Finance is
     * available (module spec §11.5: "Cette action est irréversible" also
     * covers the money side).
     *
     * **The article's files go with it** (issue #1505): its cover and the
     * images only its text names, through Core\File\AttachedFileRemover
     * — the row first, the bytes second. A file another article still
     * uses is kept (Service\BodyImageAccess::reclaimableWithArticle()).
     * No catch-up for articles deleted before this existed.
     */
    public function delete(int $id): ArticleDeletion
    {
        // Only a draft is deleted (issue #845), whoever asks: an article
        // that is online or scheduled goes back to draft first. Checked
        // here, where every route to a deletion passes.
        $article = $this->articleRepository->findById($id);
        if ($article !== null) {
            self::assertNotImported($article);
        }
        if ($article !== null && $article->status !== Article::STATUS_DRAFT) {
            throw new NewsException('Pour supprimer cette actualité, repassez-la d\'abord en brouillon.');
        }

        $form = $this->formRepository->findByArticleId($id);
        $responsesDeleted = $form !== null ? ($this->responseRepository?->countByFormId($form->id) ?? 0) : 0;
        // Read now: the text that names the images is deleted just below.
        $fileIds = $this->bodyImages?->reclaimableWithArticle($id) ?? [];

        $receivablesDeleted = 0;
        if ($form !== null && $this->expectedReceivable !== null) {
            $receivablesDeleted = $this->expectedReceivable->deleteReceivablesForSource('news', $form->id);
        }

        $this->editableContentService->delete(self::bodyContentKey($id));
        $this->articleRepository->delete($id);

        return new ArticleDeletion($responsesDeleted, $receivablesDeleted, $this->removeStoredFiles($fileIds));
    }

    /**
     * Takes stored files nothing references any more off the disk and out
     * of `files`; returns how many it removed. A no-op where the
     * composition root gave no remover (a test that is not about files).
     *
     * @param list<int> $fileIds
     */
    private function removeStoredFiles(array $fileIds): int
    {
        if ($this->fileRemover === null) {
            return 0;
        }

        $removed = 0;
        foreach ($fileIds as $fileId) {
            if ($this->fileRepository->findById($fileId) === null) {
                continue;
            }
            // Counted only when the bytes went too: the journal line says
            // how many files left the disk, not how many rows were tried.
            if ($this->fileRemover->removeOrphan($fileId)) {
                $removed++;
            }
        }

        return $removed;
    }

    public function markHasForm(int $articleId, bool $hasForm): void
    {
        $this->articleRepository->setHasForm($articleId, $hasForm);
    }

    /**
     * The lock of an imported article (D11), in one place: every method of
     * this service that changes an article calls it first, and so do
     * Service\FormService and Service\ResponseService for the article's form
     * and responses — whichever route, controller or future caller reaches
     * them.
     *
     * @throws NewsException
     */
    public static function assertNotImported(Article $article): void
    {
        if ($article->isImported()) {
            throw new NewsException(self::IMPORTED_READ_ONLY_MESSAGE);
        }
    }

    private function requireArticle(int $id): Article
    {
        $article = $this->articleRepository->findById($id);
        if ($article === null) {
            throw new NewsException('Article introuvable.');
        }

        return $article;
    }

    /**
     * A stored DATETIME as an instant, or null when it is empty or will
     * not read — never « now », which a bare constructor would answer for
     * an empty string.
     */
    private static function readDate(?string $value): ?\DateTimeImmutable
    {
        return DateInput::fromStorage($value);
    }

    private function assertValidVisibility(string $visibility): void
    {
        if (!in_array($visibility, Article::VISIBILITIES, true)) {
            throw new NewsException('Visibilité invalide.');
        }
    }

    private function assertValidSummary(string $summary): void
    {
        if (trim($summary) === '') {
            throw new NewsException('Un résumé en une phrase est obligatoire.');
        }
    }

    /**
     * Only a PUBLIC article may be indexed (issue #845): every other
     * visibility is forced to « not indexed », with no keywords and no
     * stop date — enforced here (service layer), not only greyed out in
     * the editor (module spec §16).
     *
     * Each of the others fails for its own reason: a direct_link article
     * is deliberately in no list; an `identified`, `chief` or `admin` one
     * would be advertised by a search engine to visitors who then land on
     * a refusal.
     *
     * A public article that is not online yet may keep the setting: it is
     * stored, and the page stays `noindex` until it is online, because no
     * visitor — crawler included — is shown it before then.
     *
     * Note this is NOT the og: question, and the two parted ways with
     * issue #211. A preview is built for a link somebody chose to post;
     * indexing publishes the page to everybody who searches, forever,
     * asked by nobody. `identified` now gets the first and still refuses
     * the second — see Repository\Article::SOCIALLY_SHAREABLE_
     * VISIBILITIES.
     *
     * @return array{0: bool, 1: ?string, 2: ?string}
     */
    private function enforceSeoRules(
        string $visibility,
        bool $isIndexed,
        ?string $seoKeywords,
        ?string $seoStopDate
    ): array
    {
        if ($visibility !== Article::VISIBILITY_PUBLIC) {
            return [false, null, null];
        }

        return [$isIndexed, $seoKeywords, $seoStopDate];
    }
}
