<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Support;

use Modules\Finance\Api\MovementNoteImportInterface;
use Modules\Finance\Api\NotedMovement;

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
        bool $categoryIsManual = true
    ): void {
        $this->movements[$id] = new NotedMovement(
            $id,
            $accountId,
            $date,
            $counterpartyIban,
            $bankText,
            $categoryId,
            $comment,
            $categoryIsManual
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

    public function categoryIdByName(string $name): ?int
    {
        return $this->categories[$name] ?? null;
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
            $categoryId !== null || $movement->categoryIsManual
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
