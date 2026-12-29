<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Service\TextNormalizerService;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Api\MovementNoteImportInterface;
use Modules\Finance\Api\NotedMovement;
use Modules\Finance\Parser\BnpBankReference;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;

/**
 * The finance side of « Catégories et commentaires des mouvements » (data
 * migration, issue #2074): see Api\MovementNoteImportInterface.
 *
 * The journal line is the one the movements page writes for the same edit
 * (`movement_updated`), with its origin, and never the comment, an amount
 * or a name (specifications.md §48.5ter).
 */
final class MovementNoteImportService implements MovementNoteImportInterface
{
    /** The width of `finance_categories.name`. */
    private const MAX_CATEGORY_NAME = 100;

    public function __construct(
        private AccountRepository $accounts,
        private TransactionRepository $transactions,
        private CategoryRepository $categories,
        private EncryptionService $encryption,
        private ?JournalService $journal = null
    ) {
    }

    public function accountIdsForIban(string $iban): array
    {
        $normalized = IbanNormalizer::normalize($iban);
        if ($normalized === '') {
            return [];
        }

        $blindIndex = $this->encryption->blindIndex($normalized, 'finance_iban');
        $ids = [];
        foreach ($this->accounts->findAllByIbanBlindIndex($blindIndex) as $account) {
            $ids[] = $account->id;
        }

        return $ids;
    }

    public function movementsOf(array $accountIds, int $amountCents, string $fromDate, string $toDate): array
    {
        return array_map(
            [self::class, 'noted'],
            $this->transactions->findByAccountsAmountBetween($accountIds, $amountCents, $fromDate, $toDate)
        );
    }

    public function bankReferenceIn(string $details, string $communication): ?string
    {
        return BnpBankReference::extractWhole($details, $communication);
    }

    public function mentionsBankReference(string $details): bool
    {
        return BnpBankReference::isMentioned($details);
    }

    public function movementsWithBankReferences(array $accountIds, array $bankReferences): array
    {
        return array_map(
            [self::class, 'noted'],
            $this->transactions->findByAccountsBankReferences($accountIds, $bankReferences)
        );
    }

    private static function noted(Transaction $movement): NotedMovement
    {
        $counterparty = IbanNormalizer::normalize((string) $movement->counterpartyAccount);

        return new NotedMovement(
            $movement->id,
            $movement->accountId,
            substr($movement->transactionDate, 0, 10),
            $counterparty !== '' ? $counterparty : null,
            trim($movement->label . ' ' . ($movement->structuredCommunication ?? '')),
            $movement->categoryId,
            $movement->comment,
            $movement->categorySource === Transaction::CATEGORY_SOURCE_MANUAL,
            $movement->bankReference,
            (int) round($movement->amount * 100)
        );
    }

    public function categoryIdByName(string $name): ?int
    {
        $wanted = TextNormalizerService::fold($name);
        if ($wanted === '') {
            return null;
        }

        $found = [];
        foreach ($this->categories->findActiveOrdered() as $category) {
            if (TextNormalizerService::fold($category->name) === $wanted) {
                $found[] = $category->id;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    public function canCreateCategory(string $name): bool
    {
        $wanted = TextNormalizerService::fold($name);
        if ($wanted === '') {
            return false;
        }
        foreach ($this->categories->findAllOrdered() as $category) {
            if (TextNormalizerService::fold($category->name) === $wanted) {
                return false;
            }
        }

        return true;
    }

    public function createCategory(string $name, ?int $actorUserAccountId): ?int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_CATEGORY_NAME) {
            return null;
        }

        return $this->categories->whileCreatingAlone(function () use ($name, $actorUserAccountId): ?int {
            // Another import may have created it while this one waited: the
            // line then takes that category rather than none.
            $existing = $this->categoryIdByName($name);
            if ($existing !== null) {
                return $existing;
            }
            if (!$this->canCreateCategory($name)) {
                return null;
            }

            return $this->insertCategory($name, $actorUserAccountId);
        });
    }

    private function insertCategory(string $name, ?int $actorUserAccountId): int
    {
        // The description is what the AI categorisation reads to tell
        // categories apart (FinanceService::createCategory()): the name says
        // the most a migration knows.
        $id = $this->categories->create($name, $name . ' (reprise de l\'ancien site)');
        $this->journal?->log(
            'finance',
            'category_created',
            'info',
            "Catégorie « {$name} » créée par la migration de données",
            ['category_id' => $id, 'origin' => 'data_migration'],
            $actorUserAccountId
        );

        return $id;
    }

    public function applyNotes(int $movementId, ?int $categoryId, ?string $comment, ?int $actorUserAccountId): bool
    {
        $movement = $this->transactions->findById($movementId);
        if ($movement === null) {
            return false;
        }
        if ($categoryId !== null && $this->categories->findById($categoryId) === null) {
            throw new FinanceException('Catégorie introuvable.');
        }

        // The same category set by a rule, the AI or a receivable is written
        // again, to become the manual choice the import promises.
        $category = $categoryId !== null
            && ($categoryId !== $movement->categoryId
                || $movement->categorySource !== Transaction::CATEGORY_SOURCE_MANUAL)
            ? $categoryId
            : null;
        $text = $comment !== null && $comment !== $movement->comment ? $comment : null;
        if ($category === null && $text === null) {
            return true;
        }

        $this->transactions->applyImportedNotes($movementId, $category, $text);
        $this->journal?->log(
            'finance',
            'movement_updated',
            'info',
            'Mouvement modifié',
            [
                'transaction_id' => $movementId,
                'origin' => 'data_migration',
                'category_changed' => $category !== null,
                'comment_changed' => $text !== null,
            ],
            $actorUserAccountId
        );

        return true;
    }
}
