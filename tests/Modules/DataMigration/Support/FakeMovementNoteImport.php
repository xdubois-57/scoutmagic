<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Support;

use Core\Service\TextNormalizerService;
use Modules\Finance\Api\MovementNoteImportInterface;
use Modules\Finance\Api\NotedMovement;
use Modules\Finance\Parser\BnpBankReference;

/**
 * The finance module's half of « Catégories et commentaires des
 * mouvements », in memory: accounts by IBAN, movements, active categories,
 * and every note applied, for the importer's own test.
 */
final class FakeMovementNoteImport implements MovementNoteImportInterface
{
    /** @var array<int, NotedMovement> */
    public array $movements = [];

    /** @var list<array{0: int, 1: ?int, 2: ?string, 3: ?int}> */
    public array $applied = [];

    /** @var array<int, int> movement id => signed cents */
    private array $cents = [];

    /** @var array<int, true> */
    private array $forgottenOnApply = [];

    /** @var list<array{0: string, 1: ?int}> name, actor — every category created */
    public array $created = [];

    /** @var int how many times movementsWithBankReferences() was asked */
    public int $referenceLookups = 0;

    /** @var array<string, true> names a disabled category already bears */
    public array $disabled = [];

    /**
     * @param array<string, list<int>> $accountsByIban
     * @param array<string, int> $categories name => id
     */
    public function __construct(private array $accountsByIban, private array $categories)
    {
    }

    public function add(
        int $id,
        string $date,
        int $cents,
        ?string $counterpartyIban = null,
        string $bankText = '',
        ?int $categoryId = null,
        ?string $comment = null,
        int $accountId = 1,
        bool $categoryIsManual = true,
        ?string $bankReference = null
    ): void {
        $this->movements[$id] = new NotedMovement(
            $id,
            $accountId,
            $date,
            $counterpartyIban,
            $bankText,
            $categoryId,
            $comment,
            $categoryIsManual,
            $bankReference,
            $cents
        );
        $this->cents[$id] = $cents;
    }

    public function accountIdsForIban(string $iban): array
    {
        return $this->accountsByIban[$iban] ?? [];
    }

    public function movementsOf(array $accountIds, int $amountCents, string $fromDate, string $toDate): array
    {
        $found = [];
        foreach ($this->movements as $id => $movement) {
            if (in_array($movement->accountId, $accountIds, true)
                && $this->cents[$id] === $amountCents
                && $movement->date >= $fromDate
                && $movement->date <= $toDate
            ) {
                $found[] = $movement;
            }
        }

        return $found;
    }

    /** The finance module's own reading: one rule with its statement import. */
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
        $this->referenceLookups++;
        $found = [];
        foreach ($this->movements as $movement) {
            if (in_array($movement->accountId, $accountIds, true)
                && $movement->bankReference !== null
                && in_array($movement->bankReference, $bankReferences, true)
            ) {
                $found[] = $movement;
            }
        }

        return $found;
    }

    /** Folded as the finance module folds a name: case, accents and spacing do not count. */
    public function categoryIdByName(string $name): ?int
    {
        foreach ($this->categories as $known => $id) {
            if (TextNormalizerService::fold($known) === TextNormalizerService::fold($name)) {
                return $id;
            }
        }

        return null;
    }

    public function canCreateCategory(string $name): bool
    {
        foreach (array_keys($this->categories + $this->disabled) as $known) {
            if (TextNormalizerService::fold((string) $known) === TextNormalizerService::fold($name)) {
                return false;
            }
        }

        return TextNormalizerService::fold($name) !== '';
    }

    public function createCategory(string $name, ?int $actorUserAccountId): ?int
    {
        $existing = $this->categoryIdByName($name);
        if ($existing !== null) {
            return $existing;
        }
        if (!$this->canCreateCategory($name)) {
            return null;
        }
        $id = 1000 + count($this->created);
        $this->categories[$name] = $id;
        $this->created[] = [$name, $actorUserAccountId];

        return $id;
    }

    public function applyNotes(int $movementId, ?int $categoryId, ?string $comment, ?int $actorUserAccountId): bool
    {
        $movement = $this->movements[$movementId] ?? null;
        if ($movement === null || isset($this->forgottenOnApply[$movementId])) {
            return false;
        }
        $this->applied[] = [$movementId, $categoryId, $comment, $actorUserAccountId];
        $this->movements[$movementId] = new NotedMovement(
            $movement->id,
            $movement->accountId,
            $movement->date,
            $movement->counterpartyIban,
            $movement->bankText,
            $categoryId ?? $movement->categoryId,
            $comment ?? $movement->comment,
            $categoryId !== null || $movement->categoryIsManual,
            $movement->bankReference,
            $movement->amountCents
        );

        return true;
    }

    /**
     * The finance module loses this movement at the moment it is written: it
     * was found, then purged before the write.
     */
    public function forgetOnApply(int $id): void
    {
        $this->forgottenOnApply[$id] = true;
    }
}
