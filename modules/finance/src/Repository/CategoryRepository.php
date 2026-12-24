<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

use Core\Database\AdvisoryLock;

class CategoryRepository
{
    /** Held across « is this name free? » and the insert that takes it. */
    public const CREATION_LOCK = 'finance_category_creation';

    /**
     * How long a creation waits for another one to finish: two imports
     * bringing the same new category is the case the lock exists for, and
     * its critical section is two queries (AdvisoryLock's bounded exception).
     */
    private const CREATION_LOCK_WAIT_SECONDS = 5;

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Runs $work while no other caller of this method runs it, so that a
     * check by name and the insert it allows are one step (issue #2074:
     * two imports bringing « Dons » at once would otherwise both find it
     * free and create it twice).
     *
     * Inside a transaction, the lock is NOT released when $work returns:
     * the insert is not yet committed, and a second import taking the lock
     * then would not see it and create the category again. It is held
     * until this connection closes — the end of the request or of the
     * scheduled pass, the next import waiting at most
     * CREATION_LOCK_WAIT_SECONDS before its line fails and is retried.
     * `GET_LOCK()` taken again by the same connection does not block it.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws \RuntimeException when the lock cannot be taken in time
     */
    public function whileCreatingAlone(callable $work): mixed
    {
        if (!AdvisoryLock::acquire($this->pdo, self::CREATION_LOCK, self::CREATION_LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another category is being created; try again.');
        }
        $committedHere = !$this->pdo->inTransaction();
        try {
            return $work();
        } finally {
            if ($committedHere) {
                AdvisoryLock::release($this->pdo, self::CREATION_LOCK);
            }
        }
    }

    /**
     * @return Category[]
     */
    public function findAllOrdered(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM finance_categories ORDER BY sort_order ASC, id ASC');
        $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        return array_map([$this, 'hydrate'], $rows);
    }

    /**
     * @return Category[]
     */
    public function findActiveOrdered(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM finance_categories WHERE is_active = 1 ORDER BY sort_order ASC, id '
            . 'ASC');
        $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        return array_map([$this, 'hydrate'], $rows);
    }

    public function findById(int $id): ?Category
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_categories WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * $accountId is set only by Service\AccountTransferCategoryService,
     * for the one auto-generated "Virement <compte>" category it keeps in
     * sync with an active account — never for a default/custom category
     * an admin creates by hand. $isDefault is set only by
     * Service\FinanceService::ensureDefaultCategories()/
     * resetDefaultCategories(), for the config page's "Par défaut" badge.
     */
    public function create(string $name, string $description = '', ?int $accountId = null, bool $isDefault = false): int
    {
        $stmt = $this->pdo->query('SELECT COALESCE(MAX(sort_order), -1) FROM finance_categories');
        $nextOrder = ((int) ($stmt !== false ? $stmt->fetchColumn() : -1)) + 1;

        $stmt = $this->pdo->prepare('INSERT INTO finance_categories (name, description, sort_order, account_id, '
            . 'is_default) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$name, $description, $nextOrder, $accountId, $isDefault ? 1 : 0]);
        return (int) $this->pdo->lastInsertId();
    }

    public function update(int $id, string $name, string $description): void
    {
        $stmt = $this->pdo->prepare('UPDATE finance_categories SET name = ?, description = ? WHERE id = ?');
        $stmt->execute([$name, $description, $id]);
    }

    /**
     * Used only by Service\FinanceService's one-time backfill for a
     * default category that already existed before description/is_default
     * were introduced — sets both at once rather than overloading
     * update(), which would otherwise need a $name an admin never asked
     * to change.
     */
    public function backfillDefaultMetadata(int $id, string $description): void
    {
        $stmt = $this->pdo->prepare('UPDATE finance_categories SET description = ?, is_default = 1 WHERE id = ?');
        $stmt->execute([$description, $id]);
    }

    /**
     * Finds the auto-generated "Virement <compte>" category for an
     * account, if Service\AccountTransferCategoryService has created one
     * yet — used to update-in-place (name change, IBAN change) rather
     * than ever matching by name, which is free text an admin can rename.
     */
    public function findByAccountId(int $accountId): ?Category
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_categories WHERE account_id = ?');
        $stmt->execute([$accountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    public function setActive(int $id, bool $active): void
    {
        $stmt = $this->pdo->prepare('UPDATE finance_categories SET is_active = ? WHERE id = ?');
        $stmt->execute([$active ? 1 : 0, $id]);
    }

    /**
     * Whether a receivable still names this category (issue #838) — the
     * payments it will receive take it, so deleting it would silently
     * leave them to the rules and the AI.
     */
    public function isNamedByAReceivable(int $id): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM finance_expected_receivables WHERE category_id = ? LIMIT 1');
        $stmt->execute([$id]);

        return $stmt->fetchColumn() !== false;
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM finance_categories WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Category
    {
        return new Category(
            id: (int) $row['id'],
            name: (string) $row['name'],
            description: (string) $row['description'],
            isActive: (bool) $row['is_active'],
            sortOrder: (int) $row['sort_order'],
            accountId: $row['account_id'] !== null ? (int) $row['account_id'] : null,
            isDefault: (bool) $row['is_default']
        );
    }
}
