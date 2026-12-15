<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Service;

use Core\File\AttachedFileRemover;
use Core\File\FileRepository;
use Core\File\UploadException;
use Core\File\UploadHandler;
use Core\Photo\ImageVariantService;
use Modules\Finance\Api\FinanceAccountInterface;
use Modules\News\Repository\Article;
use Modules\News\Repository\FormField;
use Modules\News\Repository\NewsForm;

/**
 * « Dupliquer » (issue #1775): a new, independent DRAFT built from an
 * article and its form — the event of next year prepared from this
 * year's, without rebuilding every question by hand.
 *
 * **What is copied is a definition, never a history.** The title (marked
 * as a copy), the summary, the visibility and its indexing, every field
 * in its order with its options, caps and prices, the texts, the ticket
 * switch and the access rules. Never a response, a receivable, a ticket,
 * an entry, a digest already sent, a publication or a schedule: the copy
 * gets new ids for everything, starts every counter at zero, has its own
 * short link and its own author — whoever asked for it.
 *
 * **Left empty on purpose**: the three dates of the event (opening,
 * closing, the event itself) — the person fills in those of the new
 * edition, nothing shifts them by a year — and « Forcer la fermeture ».
 * The digest goes to the address a new article starts with, the signed-in
 * author's, never the old form's. A search-engine stop date already past
 * is not carried over.
 *
 * **The cover is a new file**, a copy of the bytes: a cover belongs to its
 * article (File\NewsCoverOwnershipChecker), and moving the original's
 * ownership would close it on the source. The images of the text stay
 * the same files, which Service\BodyImageAccess already shares between
 * the texts naming them.
 *
 * **One transaction** for the article, its short link and its form: a
 * refused field or finance setting leaves nothing behind. The cover copy
 * is the one write outside it — bytes are not transactional — and is
 * removed again if the rest fails.
 *
 * A Finances account or category that is not on offer any more is not
 * written — the picker's own rule (Controller\NewsController::
 * resolveFormFinanceAccountId()) — and the result says so, for the person
 * to choose again before publishing.
 */
final class ArticleDuplicator
{
    /** The prefix that tells the copy from its source in every list. */
    public const TITLE_PREFIX = 'Copie de — ';

    private const TITLE_MAX_LENGTH = 255;
    private const COVER_DIRECTORY = 'news/images';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly ArticleService $articles,
        private readonly FormService $forms,
        private readonly UploadHandler $uploadHandler,
        private readonly FileRepository $files,
        private readonly string $storagePath,
        private readonly ?AttachedFileRemover $fileRemover = null,
        private readonly ?ImageVariantService $imageVariants = null,
        private readonly ?FinanceAccountInterface $finance = null
    ) {
    }

    /**
     * Builds the copy of $source for account $accountId, whose address
     * ($accountEmail) the new form's digest starts with.
     *
     * @throws NewsException a refusal fit for the person — an imported
     *         article, a cover that cannot be copied, a rule of the
     *         ordinary creation (summary, image) the source no longer meets
     */
    public function duplicate(
        Article $source,
        int $accountId,
        ?string $accountEmail,
        ?\DateTimeImmutable $today = null
    ): ArticleDuplication {
        // History stays history (D11): the source of a copy too.
        ArticleService::assertNotImported($source);

        $sourceForm = $this->forms->findByArticleId($source->id);
        $fields = $this->copiedFields($source, $sourceForm);
        [$financeAccountId, $financeCategoryId, $financeDropped] = $this->financeChoice($sourceForm, $fields);

        $coverId = $this->copyCover($source->imageFileId, $source->visibility, $accountId);

        // From here on, any failure before the commit takes the copied
        // cover with it — its variants and the transaction's start included.
        try {
            foreach (ImageVariantService::VARIANTS as $variant) {
                if ($coverId !== null) {
                    $this->imageVariants?->generate($coverId, $variant);
                }
            }

            $this->pdo->beginTransaction();
            $copy = $this->articles->create(
                self::copyTitle($source->title),
                $source->visibility,
                $source->isIndexed,
                $source->seoKeywords,
                self::stillValidStopDate($source->seoStopDate, $today ?? new \DateTimeImmutable('today')),
                $accountId,
                (string) $source->summary,
                $coverId
            );

            $this->forms->save($copy->id, [
                'access' => $sourceForm->access ?? (
                    in_array($source->visibility, [Article::VISIBILITY_PUBLIC, Article::VISIBILITY_DIRECT_LINK], true)
                        ? NewsForm::ACCESS_PUBLIC
                        : NewsForm::ACCESS_IDENTIFIED
                ),
                'response_limit' => $sourceForm->responseLimit ?? NewsForm::RESPONSE_LIMIT_UNLIMITED,
                'opens_at' => null,
                'closes_at' => null,
                'is_force_closed' => false,
                'response_role_min' => $sourceForm->responseRoleMin ?? 'chief',
                'digest_email' => $accountEmail,
                'finance_account_id' => $financeAccountId,
                'finance_category_id' => $financeCategoryId,
                'issues_ticket' => $sourceForm !== null && $sourceForm->issuesTicket,
                'event_date' => null,
                'event_location' => $sourceForm?->eventLocation,
            ], $fields);

            // Read back before the commit: a failed read after it would
            // leave a draft its caller never hears of.
            $copy = $this->articles->findById($copy->id) ?? $copy;
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->discardCover($coverId);
            throw $e;
        }

        return new ArticleDuplication($copy, $financeDropped);
    }

    /** « Copie de — <title> », cut to what the column holds. */
    public static function copyTitle(string $title): string
    {
        return mb_substr(self::TITLE_PREFIX . $title, 0, self::TITLE_MAX_LENGTH, 'UTF-8');
    }

    /**
     * A stop date still to come, today included, is kept; one already past would stop the
     * new article's indexing before it is even published, so the copy
     * starts without one — as a new article does.
     */
    public static function stillValidStopDate(?string $stopDate, \DateTimeImmutable $today): ?string
    {
        if ($stopDate === null || $stopDate === '') {
            return null;
        }

        // Inclusive, as Article::isEffectivelyIndexed() reads it.
        return $stopDate >= $today->format('Y-m-d') ? $stopDate : null;
    }

    /**
     * The source's fields as new ones: no id, so FormService creates every
     * row afresh — and with it a counter at zero and no peak. The leading
     * text block an article saved before the form existed keeps in its old
     * body is carried as that block, as the editor shows it.
     *
     * @return list<array{id: null, field_type: string, label: ?string, is_required: bool,
     *     options_source: ?string, options_manual: ?string, capacity_max: ?int,
     *     price_per_unit: ?float, confirmation_text: ?string}>
     */
    private function copiedFields(Article $source, ?NewsForm $sourceForm): array
    {
        $fields = $sourceForm !== null ? $this->forms->getFields($sourceForm->id) : [];
        $copied = array_map(static fn (FormField $field): array => [
            'id' => null,
            'field_type' => $field->fieldType,
            'label' => $field->label,
            'is_required' => $field->isRequired,
            'options_source' => $field->optionsSource,
            'options_manual' => $field->optionsManual,
            'capacity_max' => $field->capacityMax,
            'price_per_unit' => $field->pricePerUnit,
            'confirmation_text' => $field->confirmationText,
        ], $fields);

        if ($copied === []) {
            $legacyBody = $this->articles->getBodyHtml($source->id);
            $copied[] = [
                'id' => null,
                'field_type' => FormField::TYPE_TEXT,
                'label' => null,
                'is_required' => false,
                'options_source' => null,
                'options_manual' => null,
                'capacity_max' => null,
                'price_per_unit' => null,
                'confirmation_text' => $legacyBody !== '' ? $legacyBody : null,
            ];
        }

        return array_values($copied);
    }

    /**
     * The source's account and category, as far as the picker still offers
     * them. Only a priced form shows the picker: there, both go together or
     * neither does — FormService refuses a priced form naming an account and
     * no category, and the copy must be saved — and what is dropped is said,
     * so that the person picks both again. An unpriced form carries the
     * section's default account the hidden picker arrived with: whatever
     * cannot follow is dropped silently, nothing the person chose is lost.
     *
     * @param list<array<string, mixed>> $fields the copy's fields
     * @return array{0: ?int, 1: ?int, 2: bool} account, category, whether
     *         something the person had chosen was left out
     */
    private function financeChoice(?NewsForm $sourceForm, array $fields): array
    {
        $account = $sourceForm?->financeAccountId;
        $category = $sourceForm?->financeCategoryId;
        if ($account === null && $category === null) {
            return [null, null, false];
        }

        $accountOffered = $account !== null && in_array(
            $account,
            array_map(static fn (array $a): int => (int) $a['id'], $this->finance?->getConfiguredAccounts() ?? []),
            true
        );
        $categoryOffered = $category !== null && in_array(
            $category,
            array_map(static fn (array $c): int => (int) $c['id'], $this->finance?->getCategories() ?? []),
            true
        );

        $priced = array_filter(
            $fields,
            static fn (array $field): bool => (float) ($field['price_per_unit'] ?? 0.0) > 0.0
        ) !== [];
        if (!$priced) {
            return $accountOffered
                ? [$account, $categoryOffered ? $category : null, false]
                : [null, null, false];
        }

        // Both, or neither: an account without its category — a form saved
        // before the category existed — is what FormService refuses on a
        // priced form, and the copy must be saved.
        if (!$accountOffered || !$categoryOffered) {
            return [null, null, true];
        }

        return [$account, $category, false];
    }

    /**
     * A new file holding the same bytes as the source's cover, stored the
     * way an uploaded cover is (same directory, floor, variants).
     *
     * @throws NewsException
     */
    private function copyCover(?int $sourceFileId, string $visibility, int $accountId): ?int
    {
        if ($sourceFileId === null) {
            // ArticleService::create() refuses it with its own sentence.
            return null;
        }

        $file = $this->files->findById($sourceFileId);
        $path = $file !== null ? $this->storagePath . '/' . $file->relativePath : '';
        if ($file === null || $file->encrypted || !is_file($path)) {
            throw new NewsException(
                'L\'image de cette actualité est introuvable : elle ne peut pas être dupliquée. '
                . 'Remplacez d\'abord son image, puis réessayez.'
            );
        }

        $temporary = tempnam(sys_get_temp_dir(), 'news-cover-');
        if ($temporary === false || !copy($path, $temporary)) {
            if ($temporary !== false) {
                @unlink($temporary);
            }
            throw new NewsException('L\'image de cette actualité n\'a pas pu être copiée. Réessayez.');
        }

        try {
            $fileId = $this->uploadHandler->handle(
                [
                    'tmp_name' => $temporary,
                    'name' => $file->originalName,
                    'size' => (int) filesize($temporary),
                    'error' => UPLOAD_ERR_OK,
                ],
                self::COVER_DIRECTORY,
                [$file->mimeType],
                PHP_INT_MAX,
                ArticleService::coverImageRoleMin($visibility),
                'news',
                $accountId,
                null,
                null,
                // The stored cover was re-encoded on its way in already.
                false
            );
        } catch (UploadException $e) {
            throw new NewsException(
                'L\'image de cette actualité n\'a pas pu être copiée — l\'espace disque manque peut-être. '
                . 'Réessayez.',
                0,
                $e
            );
        } finally {
            @unlink($temporary);
        }

        return $fileId;
    }

    /** The copied cover of a copy that was not made. */
    private function discardCover(?int $coverId): void
    {
        if ($coverId !== null) {
            $this->fileRemover?->removeOrphan($coverId);
        }
    }
}
