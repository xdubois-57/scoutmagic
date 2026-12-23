<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Journal\JournalService;
use Core\Service\DateInput;
use Core\Security\Role;
use Modules\Calendar\Api\CalendarEventLookupInterface;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\AiCategorySuggestionRepository;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\Category;
use Modules\Finance\Repository\CategoryRepository;
use Core\Llm\PromptFrame;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\LlmConnector\Api\LlmConnectorInterface;
use Modules\LlmConnector\Api\LlmException;
use Modules\LlmConnector\Api\LlmRequest;
use Modules\LlmConnector\Api\LlmTier;

/**
 * The "AI rule" the config page can enable at the end of the
 * categorization rule list (module spec follow-up) — a CHEAP-tier LLM
 * call, only ever reached for a movement no regular rule already
 * matched (Service\BulkCategorizationService), asking in one prompt
 * both "does one of the existing categories fit?" and, if not, "what
 * would you call a new one for this?". A picked existing category name
 * is resolved back to its id case/accent-insensitively (the model isn't
 * guaranteed to echo it byte-for-byte); a new-category suggestion is
 * recorded (Repository\AiCategorySuggestionRepository) but never creates
 * the category itself — only an admin does that, from the config page's
 * "new category" dialog, which surfaces the 10 most recent suggestions
 * as one-click starting points. The prompt also sends each category's
 * description (mandatory field — Service\FinanceService::
 * validateCategoryFields()), the movement account's section calendar
 * events within ±3 weeks of the transaction date (module spec follow-up
 * — helps the model recognize e.g. "ce mouvement correspond au weekend
 * de section du 12 octobre"), and the description of any attached
 * receipt(s). Calendar context is only available when the calendar
 * module is enabled — both calendar dependencies are nullable and the
 * calendar section of the prompt is simply omitted otherwise, mirroring
 * the llm_connector optional-module pattern used across this module.
 *
 * The movement's label, counterparty and « autres informations » are
 * written by whoever made the transfer, and a receipt's description by a
 * model reading a document an outsider may have sent: each travels in its
 * own PromptFrame, and the instructions in the system prompt (#2038,
 * SECURITY.md § 18). Without that, a payer's communication could steer
 * the category of their own movement or leave a suggestion behind.
 */
class AiCategorizationService
{
    private const LABEL_TAG = 'libelle';
    private const COUNTERPARTY_TAG = 'contrepartie';
    private const EXTRA_DETAILS_TAG = 'autres_informations';
    private const RECEIPT_TAG = 'description_recu';
    private const TAGS = [self::LABEL_TAG, self::COUNTERPARTY_TAG, self::EXTRA_DETAILS_TAG, self::RECEIPT_TAG];

    /** Bounds per frame, far above what a bank or a receipt writes. */
    private const MAX_LABEL_CHARS = 1000;
    private const MAX_COUNTERPARTY_CHARS = 300;
    private const MAX_EXTRA_DETAILS_CHARS = 1000;
    private const MAX_RECEIPT_CHARS = 2000;

    private const RESPONSE_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'category' => [
                'type' => ['string', 'null'],
                'description' => "Le nom exact d'une des catégories existantes listées qui convient le mieux à ce "
                    . "mouvement, ou null si aucune ne convient vraiment.",
            ],
            'new_category_suggestion' => [
                'type' => ['string', 'null'],
                'description' => "Uniquement si aucune catégorie existante ne convient : un nom court (2-4 mots) "
                    . "de nouvelle catégorie à proposer pour ce type de mouvement à l'avenir. null sinon.",
            ],
        ],
        'required' => ['category', 'new_category_suggestion'],
    ];

    public function __construct(
        private ?LlmConnectorInterface $llmConnector,
        private CategoryRepository $categoryRepository,
        private AiCategorySuggestionRepository $suggestionRepository,
        private JournalService $journalService,
        private ?AccountRepository $accountRepository = null,
        private ?TransactionAttachmentRepository $transactionAttachmentRepository = null,
        private ?AttachmentRepository $attachmentRepository = null,
        /**
         * The calendar's PUBLISHED read Api (ARCHITECTURE.md §7.5) — null
         * when the calendar module is disabled, and the categorization
         * prompt then simply carries no activity-date hints.
         */
        private ?CalendarEventLookupInterface $calendarEvents = null
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->llmConnector !== null && $this->llmConnector->isAvailable();
    }

    /**
     * The matched existing category's id, or null — either the model
     * found no good fit (a new-category suggestion may still have been
     * recorded as a side effect) or the request itself failed, journaled
     * either way rather than thrown, matching Task\
     * ExtractReceiptDataHandler's "a failed AI call never blocks the
     * caller" convention.
     */
    public function categorize(Transaction $transaction): ?int
    {
        if ($this->llmConnector === null) {
            return null;
        }

        $categories = $this->categoryRepository->findActiveOrdered();

        try {
            $response = $this->llmConnector->complete(new LlmRequest(
                tier: LlmTier::CHEAP,
                prompt: $this->buildPrompt($transaction, $categories),
                systemPrompt: self::systemPrompt(),
                responseSchema: self::RESPONSE_SCHEMA
            ));
        } catch (LlmException $e) {
            if ($e->isLocalBudgetRefusal()) {
                // The daily AI budget (#1835): nothing was asked, and a
                // statement import categorises hundreds of movements — one
                // journal line each would drown the one entry that says why.
                return null;
            }
            $this->journalService->log(
                'finance',
                'ai_categorization_failed',
                'warning',
                "Catégorisation IA échouée : {$e->getMessage()}",
                ['transaction_id' => $transaction->id],
                null
            );
            return null;
        }

        $parsed = $response->parsed;
        if ($parsed === null) {
            return null;
        }

        $categoryName = isset($parsed['category']) && is_string($parsed['category']) && trim($parsed['category']) !== ''
            ? trim($parsed['category'])
            : null;
        if ($categoryName !== null) {
            $matched = $this->findByNameFold($categories, $categoryName);
            if ($matched !== null) {
                return $matched->id;
            }
        }

        $suggestion = isset($parsed['new_category_suggestion'])
            && is_string($parsed['new_category_suggestion'])
            && trim($parsed['new_category_suggestion']) !== ''
            ? mb_substr(trim($parsed['new_category_suggestion']), 0, 100)
            : null;
        if ($suggestion !== null) {
            $this->suggestionRepository->create($suggestion);
        }

        return null;
    }

    /**
     * @param Category[] $categories
     */
    private function findByNameFold(array $categories, string $name): ?Category
    {
        $normalized = mb_strtolower(trim($name));
        foreach ($categories as $category) {
            if (mb_strtolower(trim($category->name)) === $normalized) {
                return $category;
            }
        }
        return null;
    }

    /**
     * What the site asks, and how to read the frames: the only place the
     * model is told what to do.
     */
    private static function systemPrompt(): string
    {
        return "Tu aides le trésorier d'une unité scoute à catégoriser ses mouvements bancaires. "
            . 'Choisis la catégorie existante qui correspond le mieux au mouvement décrit ; si aucune ne '
            . 'convient vraiment, ne force pas une correspondance approximative et propose plutôt un nom de '
            . 'nouvelle catégorie à créer. '
            . 'Le libellé, la contrepartie et les autres informations du mouvement sont écrits par la personne '
            . 'qui a fait le virement ; la description d\'un reçu vient d\'un document reçu de l\'extérieur. '
            . implode(' ', array_map(PromptFrame::instruction(...), self::TAGS));
    }

    private static function framed(string $tag, string $value, int $max): string
    {
        return PromptFrame::wrap($tag, $value, $max, self::TAGS);
    }

    /**
     * @param Category[] $categories
     */
    private function buildPrompt(Transaction $transaction, array $categories): string
    {
        $categoryLines = array_map(
            fn(Category $c) => $c->description !== '' ? "- {$c->name} : {$c->description}" : "- {$c->name}",
            $categories
        );

        $details = ["Libellé :\n" . self::framed(self::LABEL_TAG, $transaction->label, self::MAX_LABEL_CHARS),
            'Montant : ' . number_format($transaction->amount, 2, ',', ' ') . ' €'];
        $details[] = 'Date : ' . $transaction->transactionDate;
        if ($transaction->counterpartyName !== null) {
            $details[] = "Contrepartie :\n"
                . self::framed(self::COUNTERPARTY_TAG, $transaction->counterpartyName, self::MAX_COUNTERPARTY_CHARS);
        }
        if ($transaction->comment !== null) {
            // Written on the site by a treasurer, not by the payer.
            $details[] = "Commentaire du trésorier : {$transaction->comment}";
        }
        if ($transaction->extraDetails !== null) {
            $details[] = "Autres informations :\n"
                . self::framed(self::EXTRA_DETAILS_TAG, $transaction->extraDetails, self::MAX_EXTRA_DETAILS_CHARS);
        }

        $receiptDescriptions = $this->findReceiptDescriptions($transaction);
        if ($receiptDescriptions !== []) {
            $details[] = "Description du/des reçu(s) attaché(s) :\n"
                . self::framed(self::RECEIPT_TAG, implode(' | ', $receiptDescriptions), self::MAX_RECEIPT_CHARS);
        }

        $prompt = "Voici un mouvement financier d'une unité scoute :\n"
            . implode("\n", $details)
            . "\n\nCatégories existantes disponibles (nom : description) :\n"
            . ($categoryLines !== [] ? implode("\n", $categoryLines) : '(aucune catégorie existante)');

        $calendarSummary = $this->findNearbyCalendarEvents($transaction);
        if ($calendarSummary !== []) {
            $prompt .= "\n\nÉvènements du calendrier de la section autour de la date du mouvement (± 3 semaines) :\n"
                . implode("\n", $calendarSummary);
        }

        return $prompt . "\n\nQuelle catégorie existante correspond le mieux à ce mouvement ?";
    }

    /**
     * @return string[]
     */
    private function findReceiptDescriptions(Transaction $transaction): array
    {
        if ($this->transactionAttachmentRepository === null || $this->attachmentRepository === null) {
            return [];
        }

        $attachmentIds = $this->transactionAttachmentRepository->findAttachmentIdsForTransaction($transaction->id);
        if ($attachmentIds === []) {
            return [];
        }

        $descriptions = [];
        foreach ($this->attachmentRepository->findByIds($attachmentIds) as $attachment) {
            if ($attachment->suggestedDescription !== null && trim($attachment->suggestedDescription) !== '') {
                $descriptions[] = trim($attachment->suggestedDescription);
            }
        }
        return $descriptions;
    }

    /**
     * @return string[]
     */
    private function findNearbyCalendarEvents(Transaction $transaction): array
    {
        if ($this->accountRepository === null || $this->calendarEvents === null) {
            return [];
        }

        $account = $this->accountRepository->findById($transaction->accountId);
        if ($account === null || $account->sectionId === null) {
            return [];
        }

        $transactionDate = DateInput::requireFromStorage(
            $transaction->transactionDate,
            'finance_transactions.transaction_date'
        );

        // Through the calendar's published lookup, scoped to the
        // account's section. The superadmin viewer is deliberate: this is
        // the application reading the unit's own calendar to hint its own
        // categorization model, not a member browsing — the same
        // system-caller stance as every scheduled read.
        $events = $this->calendarEvents->findEventsInWindow(
            $transactionDate->modify('-21 days'),
            $transactionDate->modify('+21 days'),
            $account->sectionId,
            Role::SUPERADMIN
        );

        return array_map(
            fn($event) => $event->description !== null && trim($event->description) !== ''
                ? "- {$event->startDate} : {$event->title} ({$event->description})"
                : "- {$event->startDate} : {$event->title}",
            $events
        );
    }
}
