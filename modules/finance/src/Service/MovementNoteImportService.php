<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Journal\JournalService;
use Core\Security\EncryptionService;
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
final class MovementNoteImportService extends ImportTargets implements MovementNoteImportInterface
{
    public function __construct(
        AccountRepository $accounts,
        private TransactionRepository $transactions,
        CategoryRepository $categories,
        EncryptionService $encryption,
        ?JournalService $journal = null
    ) {
        parent::__construct($accounts, $categories, $encryption, $journal);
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
