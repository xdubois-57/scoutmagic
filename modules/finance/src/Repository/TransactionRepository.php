<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

use Core\Database\TransactionScope;
use Core\Security\DecryptionException;
use Core\Security\EncryptionService;
use Modules\Finance\Service\StructuredCommunicationService;

class TransactionRepository
{
    /**
     * What the purge of the scout year ending on a given day takes: a
     * movement dated on or before that day AND attached to that year or to
     * an earlier one. Bound twice with the year's end date.
     *
     * Both halves matter. The balance the purge writes down is the one on
     * that day, so a movement dated later must stay even when it is attached
     * to a purged year — it is counted nowhere else (issue #2122). It goes
     * with the year of its date. And a movement attached to a later year
     * stays with that year, however early it is dated.
     */
    public const PURGEABLE = 'transaction_date <= ? AND fiscal_year_id IN '
        . '(SELECT id FROM scout_years WHERE end_date <= ?)';

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    public function findById(int $id): ?Transaction
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_transactions WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * @return Transaction[]
     */
    public function findByAccountId(int $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_transactions WHERE account_id = ? ORDER BY '
            . 'transaction_date ASC, id ASC');
        $stmt->execute([$accountId]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param int[] $ids
     * @return Transaction[]
     */
    public function findByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT * FROM finance_transactions WHERE id IN ({$placeholders}) ORDER BY "
            . "transaction_date DESC, id DESC");
        $stmt->execute(array_values($ids));
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Transactions for an account strictly after a given date — used by
     * Service\BalanceService to add up everything that happened since the
     * closest balance checkpoint.
     *
     * @return Transaction[]
     */
    public function findByAccountAfterDate(int $accountId, string $afterDate): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM finance_transactions WHERE account_id = ? AND transaction_date > ? ORDER BY '
                . 'transaction_date ASC, id ASC'
        );
        $stmt->execute([$accountId, $afterDate]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** The day of the account's oldest movement (`Y-m-d`), null when it has none. */
    public function firstMovementDate(int $accountId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT MIN(transaction_date) FROM finance_transactions WHERE account_id = ?');
        $stmt->execute([$accountId]);
        $date = $stmt->fetchColumn();

        return is_string($date) ? $date : null;
    }

    /**
     * The debits of an account booked on or after $sinceDate (`Y-m-d`),
     * oldest first — what a refund made without its communication is
     * looked for among (Service\ReceivableAllocationService::
     * refundCandidatesFor()). Filtered in SQL on the three columns kept in
     * the clear, so only those debits are decrypted, never the account's
     * whole history.
     *
     * @return Transaction[]
     */
    public function findDebitsSince(int $accountId, string $sinceDate): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM finance_transactions WHERE account_id = ? AND amount < 0 AND transaction_date >= ? '
                . 'ORDER BY transaction_date ASC, id ASC'
        );
        $stmt->execute([$accountId, $sinceDate]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The credits of an account of exactly $amountCents, booked on or
     * after $sinceDate (`Y-m-d`), oldest first — what a payment made
     * without its communication is looked for among
     * (Service\ReceivableAllocationService::paymentCandidatesFor()).
     * Filtered in SQL on the columns kept in the clear, so only credits of
     * that very amount are decrypted, never the account's whole history.
     *
     * @return Transaction[]
     */
    public function findCreditsOfAmountSince(int $accountId, int $amountCents, string $sinceDate): array
    {
        if ($amountCents <= 0) {
            return [];
        }

        // The DECIMAL column compared with the decimal spelling of the
        // cents, never with a float PHP computed.
        $stmt = $this->pdo->prepare(
            'SELECT * FROM finance_transactions WHERE account_id = ? AND amount = ? AND transaction_date >= ? '
                . 'ORDER BY transaction_date ASC, id ASC'
        );
        $stmt->execute([
            $accountId,
            sprintf('%d.%02d', intdiv($amountCents, 100), $amountCents % 100),
            $sinceDate,
        ]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The movements of these accounts of exactly this SIGNED amount, in
     * cents, dated from $fromDate to $toDate inclusive (`Y-m-d`), oldest
     * first — what a line of a former site's export is looked for among
     * (Service\MovementNoteImportService, issue #2074). Filtered in SQL on
     * the columns kept in the clear, so only movements of that very amount
     * are decrypted.
     *
     * @param list<int> $accountIds
     * @return Transaction[]
     */
    public function findByAccountsAmountBetween(
        array $accountIds,
        int $amountCents,
        string $fromDate,
        string $toDate
    ): array {
        if ($accountIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($accountIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM finance_transactions WHERE account_id IN ({$placeholders}) AND amount = ? "
                . 'AND transaction_date >= ? AND transaction_date <= ? ORDER BY transaction_date ASC, id ASC'
        );
        $absolute = abs($amountCents);
        $stmt->execute([
            ...$accountIds,
            // The DECIMAL column compared with the decimal spelling of the
            // cents, never with a float PHP computed.
            sprintf('%s%d.%02d', $amountCents < 0 ? '-' : '', intdiv($absolute, 100), $absolute % 100),
            $fromDate,
            $toDate,
        ]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The movements of these accounts keyed by one of these bank references
     * (issue #2222), any date, any fiscal year, by id. The references are
     * compared as the strings they are: « 0042 » is not « 42 ».
     *
     * @param list<int> $accountIds
     * @param list<string> $bankReferences
     * @return list<Transaction>
     */
    public function findByAccountsBankReferences(array $accountIds, array $bankReferences): array
    {
        if ($accountIds === [] || $bankReferences === []) {
            return [];
        }

        $accounts = implode(',', array_fill(0, count($accountIds), '?'));
        $found = [];
        // A few hundred placeholders per query: a whole file's references
        // stay well under every engine's limit.
        foreach (array_chunk(array_values(array_unique($bankReferences)), 500) as $chunk) {
            $references = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT * FROM finance_transactions WHERE account_id IN ({$accounts})"
                    . " AND bank_reference IN ({$references}) ORDER BY id ASC"
            );
            $stmt->execute([...$accountIds, ...$chunk]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $found[] = $this->hydrate($row);
            }
        }

        return $found;
    }

    /**
     * A former site's category and comment on one movement (issue #2074):
     * what is given is written, what is null is kept. The category counts as
     * a manual choice, like one picked on the movements page, so neither a
     * rule, the AI nor a receivable changes it afterwards.
     */
    public function applyImportedNotes(int $id, ?int $categoryId, ?string $comment): void
    {
        if ($categoryId !== null) {
            $stmt = $this->pdo->prepare(
                'UPDATE finance_transactions SET category_id = ?, category_source = ? WHERE id = ?'
            );
            $stmt->execute([$categoryId, Transaction::CATEGORY_SOURCE_MANUAL, $id]);
        }
        if ($comment !== null) {
            TransactionScope::run($this->pdo, function () use ($id, $comment): void {
                $stmt = $this->pdo->prepare('UPDATE finance_transactions SET comment = ? WHERE id = ?');
                $stmt->execute([$this->encryption->encrypt($comment, 'finance_transactions.comment'), $id]);
                $this->reindexCommunications($id);
            });
        }
    }

    /**
     * Holds one movement's row until the transaction open on this
     * connection ends (`SELECT … FOR UPDATE`), so two decisions about the
     * same movement — a refund for two different receivables, one credit
     * claimed as the payment of two — are taken one after the other, the
     * second seeing what the first wrote. Only meaningful inside a
     * transaction, which is why its callers run under
     * ExpectedReceivableRepository::withReceivableLocked(). SQLite
     * serialises writers on its own and has no `FOR UPDATE`.
     */
    public function lockForUpdate(int $id): bool
    {
        if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return true;
        }

        $lock = $this->pdo->prepare('SELECT id FROM finance_transactions WHERE id = ? FOR UPDATE');
        $lock->execute([$id]);

        // A locking read sees what is committed: false when the movement
        // is gone — typically purged by Task\PurgeOldMovementsHandler while
        // this gesture waited on its lock (issue #1442). The caller must
        // then write nothing, or the allocation would name a movement
        // that no longer exists.
        return $lock->fetchAll() !== [];
    }

    /**
     * Locks every movement the purge of the year ending on $periodEnd takes
     * from one account ({@see PURGEABLE}) — what
     * Task\PurgeOldMovementsHandler holds, after the account's receivables,
     * before reading what those movements paid (issue #1442). Any allocation
     * gesture locks its movement before writing (lockForUpdate()), so one
     * aimed at a movement being purged waits for the purge to commit and
     * then finds it gone.
     */
    public function lockPurgeable(int $accountId, string $periodEnd): void
    {
        if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return;
        }

        $lock = $this->pdo->prepare(
            'SELECT id FROM finance_transactions WHERE account_id = ? AND ' . self::PURGEABLE
            . ' ORDER BY id ASC FOR UPDATE'
        );
        $lock->execute([$accountId, $periodEnd, $periodEnd]);
        $lock->fetchAll();
    }

    /**
     * @return Transaction[]
     */
    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM finance_transactions ORDER BY transaction_date DESC, id DESC');
        $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        return array_map([$this, 'hydrate'], $rows);
    }

    /**
     * Movements page filtering (Controller\MovementController::list()).
     * account_id/fiscal_year_id/category_id are filtered in SQL;
     * $search is matched against the decrypted label/comment in PHP
     * afterwards — both are encrypted (non-deterministic ciphertext), so
     * neither can be matched with a SQL WHERE/LIKE clause. $accountIds is
     * the RBAC boundary (accounts visible to the caller's role) — null
     * means "no account restriction" and must never be passed directly
     * from user input, only from a caller that has already computed the
     * visible set (see MovementController::list()). $uncategorizedOnly
     * takes priority over $categoryId when both are set (the dashboard's
     * category filter is one dropdown with an explicit "Non catégorisé"
     * option, not two independent parameters — see
     * Controller\DashboardController).
     *
     * @param int[]|null $accountIds
     * @return Transaction[]
     */
    public function findFiltered(
        ?array $accountIds,
        ?int $fiscalYearId,
        ?int $categoryId,
        ?string $search,
        bool $uncategorizedOnly = false
    ): array {
        $sql = 'SELECT * FROM finance_transactions WHERE 1=1';
        $params = [];

        if ($accountIds !== null) {
            if ($accountIds === []) {
                return [];
            }
            $placeholders = implode(',', array_fill(0, count($accountIds), '?'));
            $sql .= " AND account_id IN ({$placeholders})";
            array_push($params, ...$accountIds);
        }
        if ($fiscalYearId !== null) {
            $sql .= ' AND fiscal_year_id = ?';
            $params[] = $fiscalYearId;
        }
        if ($uncategorizedOnly) {
            $sql .= ' AND category_id IS NULL';
        } elseif ($categoryId !== null) {
            $sql .= ' AND category_id = ?';
            $params[] = $categoryId;
        }

        $sql .= ' ORDER BY transaction_date DESC, id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $transactions = array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));

        if ($search !== null && trim($search) !== '') {
            $transactions = array_values(array_filter(
                $transactions,
                fn(Transaction $transaction) => $transaction->matchesTextSearch($search)
            ));
        }

        return $transactions;
    }

    /**
     * One page of findFiltered()'s no-search results, paginated in SQL —
     * the movements list decrypts only the rows it shows instead of the
     * account's whole history. Same WHERE and ORDER BY as findFiltered();
     * only the free-text search (which must decrypt to match — see
     * findFiltered()) still pays the full read, mirroring how
     * AttachmentRepository::findFilteredForAccount() already splits its
     * two branches.
     *
     * @return Transaction[]
     */
    public function findFilteredPage(
        int $accountId,
        ?int $fiscalYearId,
        ?int $categoryId,
        bool $uncategorizedOnly,
        int $limit,
        int $offset
    ): array {
        [$where, $params] = $this->filteredWhere($accountId, $fiscalYearId, $categoryId, $uncategorizedOnly);
        $stmt = $this->pdo->prepare(
            "SELECT * FROM finance_transactions WHERE {$where} ORDER BY transaction_date DESC, id DESC LIMIT ? OFFSET ?"
        );
        foreach ($params as $index => $value) {
            $stmt->bindValue($index + 1, $value, \PDO::PARAM_INT);
        }
        $stmt->bindValue(count($params) + 1, $limit, \PDO::PARAM_INT);
        $stmt->bindValue(count($params) + 2, $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The row count behind findFilteredPage() — a COUNT(*), never a
     * materialize-then-count.
     */
    public function countFiltered(int $accountId, ?int $fiscalYearId, ?int $categoryId, bool $uncategorizedOnly): int
    {
        [$where, $params] = $this->filteredWhere($accountId, $fiscalYearId, $categoryId, $uncategorizedOnly);
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM finance_transactions WHERE {$where}");
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array{0: string, 1: array<int, int>}
     */
    private function filteredWhere(int $accountId, ?int $fiscalYearId, ?int $categoryId, bool $uncategorizedOnly): array
    {
        $where = 'account_id = ?';
        $params = [$accountId];
        if ($fiscalYearId !== null) {
            $where .= ' AND fiscal_year_id = ?';
            $params[] = $fiscalYearId;
        }
        if ($uncategorizedOnly) {
            $where .= ' AND category_id IS NULL';
        } elseif ($categoryId !== null) {
            $where .= ' AND category_id = ?';
            $params[] = $categoryId;
        }

        return [$where, $params];
    }

    /**
     * Per-category income/expense/total for an account's fiscal year —
     * backs Service\FinanceService::getCategorySummary(). Pure SQL
     * aggregation: category_id and amount are both plain columns, so
     * there's nothing here that needs decrypting.
     *
     * Ordered by net balance, highest first (issue #2092); name then id
     * settle equal balances, so the order never depends on the engine.
     *
     * @return array<int, array{category_id: ?int, category_name: ?string, income: float, expense: float, total: float}>
     */
    public function getCategorySummary(int $accountId, int $fiscalYearId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                t.category_id AS category_id,
                c.name AS category_name,
                SUM(CASE WHEN t.amount > 0 THEN t.amount ELSE 0 END) AS income,
                SUM(CASE WHEN t.amount < 0 THEN -t.amount ELSE 0 END) AS expense,
                SUM(t.amount) AS total
             FROM finance_transactions t
             LEFT JOIN finance_categories c ON c.id = t.category_id
             WHERE t.account_id = ? AND t.fiscal_year_id = ?
             GROUP BY t.category_id, c.name
             ORDER BY total DESC, category_name ASC, category_id ASC'
        );
        $stmt->execute([$accountId, $fiscalYearId]);

        return array_map(
            fn(array $row) => [
                'category_id' => $row['category_id'] !== null ? (int) $row['category_id'] : null,
                'category_name' => $row['category_name'] !== null ? (string) $row['category_name'] : null,
                'income' => (float) $row['income'],
                'expense' => (float) $row['expense'],
                'total' => (float) $row['total'],
            ],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * Backs the dashboard's alert banner ("N mouvements non catégorisés").
     */
    public function countUncategorized(int $accountId, int $fiscalYearId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM finance_transactions WHERE account_id = ? AND fiscal_year_id = ? AND category_id IS '
                . 'NULL'
        );
        $stmt->execute([$accountId, $fiscalYearId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Un-links every transaction from a category being removed — done
     * explicitly rather than relying on the schema's ON DELETE SET NULL,
     * so the behavior doesn't depend on the underlying database engine
     * actually enforcing that FK action.
     *
     * The only caller is Service\AccountTransferCategoryService::
     * removeFor(), which drops an account's derived "Virement <compte>"
     * category when the account stops being eligible for one. Note this is
     * NOT what Service\FinanceService::deleteCategory() does: an
     * admin-facing category deletion is *refused* while any movement still
     * references it.
     */
    public function clearCategory(int $categoryId): void
    {
        $stmt = $this->pdo->prepare('UPDATE finance_transactions SET category_id = NULL, category_source = NULL WHERE '
            . 'category_id = ?');
        $stmt->execute([$categoryId]);
    }

    /**
     * Backs the dashboard's "Mouvements" metric box — a plain COUNT(*),
     * never findByAccountId()'s full decrypt-every-label hydration, since
     * only the number is needed here.
     */
    public function countByAccountId(int $accountId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM finance_transactions WHERE account_id = ?');
        $stmt->execute([$accountId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Backs Service\FinanceService::deleteCategory()'s "referenced by a
     * movement" guard.
     */
    public function countByCategoryId(int $categoryId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM finance_transactions WHERE category_id = ?');
        $stmt->execute([$categoryId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Every category currently referenced by at least one movement, with
     * its count — one GROUP BY query rather than one countByCategoryId()
     * call per category. Backs the categories config page's disabled
     * delete button (Controller\ConfigCategoryController::index()).
     *
     * @return array<int, int> category_id => count
     */
    public function countGroupedByCategory(): array
    {
        $stmt = $this->pdo->query(
            'SELECT category_id, COUNT(*) AS c FROM finance_transactions WHERE category_id IS NOT NULL GROUP BY '
                . 'category_id'
        );
        $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['category_id']] = (int) $row['c'];
        }
        return $counts;
    }

    public function create(
        int $accountId,
        int $fiscalYearId,
        ?string $bankReference,
        string $transactionDate,
        string $label,
        float $amount,
        ?int $categoryId,
        ?string $comment,
        string $source,
        ?string $importedAt,
        ?string $counterpartyName = null,
        ?string $counterpartyAccount = null,
        ?string $extraDetails = null,
        ?string $categorySource = null,
        ?string $structuredCommunication = null
    ): int {
        $communications = StructuredCommunicationService::extractFrom(
            $structuredCommunication,
            $label,
            $comment,
            $extraDetails
        );
        $row = [
            $accountId,
            $fiscalYearId,
            $bankReference,
            $transactionDate,
            $this->encryption->encrypt($label, 'finance_transactions.label'),
            $amount,
            $categoryId,
            $categoryId !== null ? $categorySource : null,
            $comment !== null ? $this->encryption->encrypt($comment, 'finance_transactions.comment') : null,
            $counterpartyName !== null
                ? $this->encryption->encrypt($counterpartyName, 'finance_transactions.counterparty_name')
                : null,
            $counterpartyAccount !== null
                ? $this->encryption->encrypt($counterpartyAccount, 'finance_transactions.counterparty_account')
                : null,
            $extraDetails !== null
                ? $this->encryption->encrypt($extraDetails, 'finance_transactions.extra_details')
                : null,
            $source,
            $importedAt,
            $structuredCommunication !== null
                ? $this->encryption->encrypt($structuredCommunication, 'finance_transactions.structured_communication')
                : null,
        ];

        // The movement and its index entries, or neither (issue #2201).
        return TransactionScope::run($this->pdo, function () use ($row, $communications): int {
            $this->pdo->prepare(
                'INSERT INTO finance_transactions
                    (account_id, fiscal_year_id, bank_reference, transaction_date, label, amount, category_id, '
                    . 'category_source, comment, counterparty_name, counterparty_account, extra_details, source, '
                    . 'imported_at, structured_communication, communications_indexed)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
            )->execute($row);
            $id = (int) $this->pdo->lastInsertId();
            $this->indexCommunications($id, $communications);

            return $id;
        });
    }

    /** The blind index a communication is looked up by, whatever its spelling. */
    public static function communicationIndex(EncryptionService $encryption, string $communication): string
    {
        return $encryption->blindIndex(
            preg_replace('/\D/', '', $communication) ?? '',
            'finance_transactions.communication'
        );
    }

    /** @param list<string> $communications */
    private function indexCommunications(int $id, array $communications): void
    {
        foreach ($communications as $communication) {
            $this->pdo->prepare(
                'INSERT INTO finance_movement_communications (transaction_id, communication_index) VALUES (?, ?)'
            )->execute([$id, self::communicationIndex($this->encryption, $communication)]);
        }
    }

    /**
     * Rewrites the index entries of one movement from what its text says
     * now. Inside the transaction that changed the text, after the change.
     */
    private function reindexCommunications(int $id): void
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_transactions WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return;
        }
        $movement = $this->hydrate($row);
        $this->pdo->prepare('DELETE FROM finance_movement_communications WHERE transaction_id = ?')->execute([$id]);
        $found = StructuredCommunicationService::extractFrom(
            $movement->structuredCommunication,
            $movement->label,
            $movement->comment,
            $movement->extraDetails
        );
        $this->indexCommunications($id, $found);
        $this->pdo->prepare('UPDATE finance_transactions SET communications_indexed = 1 WHERE id = ?')
            ->execute([$id]);
    }

    /**
     * Whether the index may lack what a movement carries: not read yet
     * (imported before it existed), or read in vain (unreadable).
     */
    public function hasUnindexedCommunications(): bool
    {
        $stmt = $this->pdo->query('SELECT 1 FROM finance_transactions WHERE communications_indexed IN (0, 2) LIMIT 1');

        return $stmt !== false && $stmt->fetchColumn() !== false;
    }

    /**
     * Indexes the next movements not read yet, in ascending id order under
     * their locks. One that cannot be decrypted is counted and left without
     * an entry, marked apart: it must not hold the rest nor be tried again,
     * and {@see self::hasUnindexedCommunications()} still counts it.
     *
     * @return array{read: int, unreadable: int}
     */
    public function indexNextCommunications(int $limit): array
    {
        return TransactionScope::run($this->pdo, function () use ($limit): array {
            $stmt = $this->pdo->prepare(
                'SELECT id FROM finance_transactions WHERE communications_indexed = 0 ORDER BY id ASC LIMIT ?'
                . ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE')
            );
            $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
            $stmt->execute();
            $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

            $unreadable = 0;
            foreach ($ids as $id) {
                try {
                    $this->reindexCommunications($id);
                } catch (DecryptionException) {
                    $this->pdo->prepare('UPDATE finance_transactions SET communications_indexed = 2 WHERE id = ?')
                        ->execute([$id]);
                    $unreadable++;
                }
            }

            return ['read' => count($ids), 'unreadable' => $unreadable];
        });
    }

    /**
     * Every movement carrying this communication, on any account, however
     * old, credit or debit, oldest first — one indexed read (issue #2201).
     *
     * @return Transaction[]
     */
    public function findCarrying(string $communication): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.* FROM finance_transactions t'
            . ' INNER JOIN finance_movement_communications c ON c.transaction_id = t.id'
            . ' WHERE c.communication_index = ? ORDER BY t.transaction_date ASC, t.id ASC'
        );
        $stmt->execute([self::communicationIndex($this->encryption, $communication)]);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Inserts a transaction unless (account_id, bank_reference) already
     * exists — the import deduplication key (module spec follow-up
     * "itération 3": re-importing an overlapping statement range must
     * skip already-known lines). Returns null when a new row was inserted,
     * and the row already there otherwise, untouched: the caller compares
     * its date with the file's (issue #2073) without a second read.
     * counterpartyName/counterpartyAccount/extraDetails come straight
     * from Parser\StatementLine — whatever the bank export provides. A
     * $categoryId here only ever comes from Service\CategoryRuleEngine::
     * apply(), so it's always recorded as category_source = 'auto'.
     */
    public function insertOrSkip(
        int $accountId,
        int $fiscalYearId,
        string $bankReference,
        string $transactionDate,
        string $label,
        float $amount,
        ?int $categoryId,
        ?string $counterpartyName = null,
        ?string $counterpartyAccount = null,
        ?string $extraDetails = null,
        ?string $structuredCommunication = null
    ): ?KnownMovement {
        $known = $this->findKnown($accountId, $bankReference);
        if ($known !== null) {
            return $known;
        }

        $this->create(
            $accountId,
            $fiscalYearId,
            $bankReference,
            $transactionDate,
            $label,
            $amount,
            $categoryId,
            null,
            Transaction::SOURCE_IMPORT,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $counterpartyName,
            $counterpartyAccount,
            $extraDetails,
            Transaction::CATEGORY_SOURCE_AUTO,
            $structuredCommunication
        );
        return null;
    }

    /** The movement an account already holds under a bank reference. */
    public function findKnown(int $accountId, string $bankReference): ?KnownMovement
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, transaction_date, amount, fiscal_year_id, fiscal_year_by_hand'
            . ' FROM finance_transactions WHERE account_id = ? AND bank_reference = ?'
        );
        $stmt->execute([$accountId, $bankReference]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? self::knownMovement($row) : null;
    }

    /**
     * The movement insertOrSkip() found, read again under its row lock:
     * two imports of one corrected file, or a hand changing its fiscal year
     * meanwhile, each decide from what the other left. Null when it is gone.
     * Call it inside a transaction.
     */
    public function lockKnown(int $id): ?KnownMovement
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, transaction_date, amount, fiscal_year_id, fiscal_year_by_hand'
            . ' FROM finance_transactions WHERE id = ?'
            . ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE')
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? self::knownMovement($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function knownMovement(array $row): KnownMovement
    {
        return new KnownMovement(
            (int) $row['id'],
            (string) $row['transaction_date'],
            (float) $row['amount'],
            (int) $row['fiscal_year_id'],
            (bool) $row['fiscal_year_by_hand']
        );
    }

    /**
     * The bank label of a movement, read under its row lock — what an import
     * of the bank's original compares before repairing it (issue #2159).
     * Null when the movement is gone. Call it inside a transaction.
     */
    public function lockLabel(int $id): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT label FROM finance_transactions WHERE id = ?'
            . ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE')
        );
        $stmt->execute([$id]);
        $label = $stmt->fetchColumn();

        return $label !== false ? $this->encryption->decrypt((string) $label, 'finance_transactions.label') : null;
    }

    /**
     * A bank label a spreadsheet had rounded, replaced by the bank's own
     * (issue #2159): that column only — amount, date, category, comment,
     * receipts and allocations stay as they are.
     */
    public function repairLabel(int $id, string $label): void
    {
        TransactionScope::run($this->pdo, function () use ($id, $label): void {
            $this->pdo->prepare('UPDATE finance_transactions SET label = ? WHERE id = ?')
                ->execute([$this->encryption->encrypt($label, 'finance_transactions.label'), $id]);
            $this->reindexCommunications($id);
        });
    }

    /**
     * The bank corrected the day of a line already imported (issue #2073):
     * its date and its fiscal year, nothing else of the row. $byHand
     * remembers that the year is somebody's choice.
     */
    public function changeDate(int $id, string $transactionDate, int $fiscalYearId, bool $byHand): void
    {
        $this->pdo->prepare(
            'UPDATE finance_transactions SET transaction_date = ?, fiscal_year_id = ?, fiscal_year_by_hand = ?'
            . ' WHERE id = ?'
        )->execute([$transactionDate, $fiscalYearId, (int) $byHand, $id]);
    }

    /**
     * Updates only the three fields the movements page ever lets an
     * intendant change — amount/date/label/bank_reference are read-only
     * bank data (module spec follow-up "itération 3"). Always the
     * "manual" path (an admin editing the movement by hand), so
     * category_source follows $categoryId: 'manual' when a category is
     * being set, NULL alongside a cleared one. A year that changes is
     * marked as chosen by hand — before it is written: MySQL reads the
     * columns already assigned in the same UPDATE.
     */
    public function updateEditableFields(int $id, ?int $categoryId, ?string $comment, int $fiscalYearId): void
    {
        TransactionScope::run($this->pdo, function () use ($id, $categoryId, $comment, $fiscalYearId): void {
            $stmt = $this->pdo->prepare(
                'UPDATE finance_transactions SET category_id = ?, category_source = ?, comment = ?, '
                    . 'fiscal_year_by_hand = CASE WHEN fiscal_year_id <> ? THEN 1 ELSE fiscal_year_by_hand END, '
                    . 'fiscal_year_id = ? WHERE id = ?'
            );
            $stmt->execute([
                $categoryId,
                $categoryId !== null ? Transaction::CATEGORY_SOURCE_MANUAL : null,
                $comment !== null ? $this->encryption->encrypt($comment, 'finance_transactions.comment') : null,
                $fiscalYearId,
                $fiscalYearId,
                $id,
            ]);
            // The comment is free text a communication is read from too.
            $this->reindexCommunications($id);
        });
    }

    /**
     * Used by Service\BulkCategorizationService's "run the rules on every
     * uncategorized movement" backfill — touches only category_id (and
     * category_source, always 'auto' here: rules or AI, never a human),
     * unlike updateEditableFields() which also expects a comment/fiscal
     * year to write back.
     */
    /**
     * The category a movement takes from the receivable(s) it pays (issue
     * #838) — or none, when it no longer pays any that names one. Never
     * over a treasurer's own choice: the SQL leaves a `manual` row alone.
     */
    public function setCategoryFromReceivable(int $id, ?int $categoryId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE finance_transactions SET category_id = ?, category_source = ? '
            . "WHERE id = ? AND (category_source IS NULL OR category_source <> 'manual')"
        );
        $stmt->execute([$categoryId, $categoryId !== null ? Transaction::CATEGORY_SOURCE_RECEIVABLE : null, $id]);
    }

    public function setCategoryId(int $id, ?int $categoryId): void
    {
        $stmt = $this->pdo->prepare('UPDATE finance_transactions SET category_id = ?, category_source = ? WHERE id = '
            . '?');
        $stmt->execute([$categoryId, $categoryId !== null ? Transaction::CATEGORY_SOURCE_AUTO : null, $id]);
    }

    /**
     * The next uncategorized transactions after a cursor, across every
     * account — Service\BulkCategorizationService's "run the rules on every
     * uncategorized movement" backfill isn't scoped to one account, unlike
     * everywhere else category_id is queried.
     *
     * Ordered by id, and bounded by $maxId, because that run walks a
     * cursor (issue #839): a movement neither the rules nor the AI can
     * place stays uncategorized, and an order that put it first again on
     * every batch would retry it for ever. $maxId is the run's frozen
     * target, so a statement imported mid-run cannot make it endless.
     *
     * @return Transaction[]
     */
    public function findUncategorizedAfter(int $afterId, int $maxId, int $limit): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_transactions WHERE category_id IS NULL AND id > ? AND id '
            . '<= ? ORDER BY id ASC LIMIT ' . max(1, $limit));
        $stmt->execute([$afterId, $maxId]);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The highest id among uncategorized transactions, 0 when there is none
     * — the bound a categorization run freezes when it starts.
     */
    public function findMaxUncategorizedId(): int
    {
        $stmt = $this->pdo->query('SELECT MAX(id) FROM finance_transactions WHERE category_id IS NULL');

        return $stmt !== false ? (int) $stmt->fetchColumn() : 0;
    }

    /**
     * How many uncategorized transactions sit at or below $maxId — the
     * size of the run that bound announces, for its progress.
     */
    public function countUncategorizedUpTo(int $maxId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM finance_transactions WHERE category_id IS NULL AND id <= ?');
        $stmt->execute([$maxId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Records that a credit is no payment for any receivable. Only the
     * first declaration is kept: a second click changes neither when nor
     * who.
     */
    public function markNotAReceivable(int $id, ?int $actorUserAccountId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE finance_transactions SET not_a_receivable_at = CURRENT_TIMESTAMP, not_a_receivable_by = ? '
            . 'WHERE id = ? AND not_a_receivable_at IS NULL'
        );
        $stmt->execute([$actorUserAccountId, $id]);
    }

    public function deleteAllForAccount(int $accountId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM finance_transactions WHERE account_id = ?');
        $stmt->execute([$accountId]);
        return $stmt->rowCount();
    }

    /**
     * account_id for each of $ids that actually exists, keyed by id — the
     * ownership check Service\ReceiptService::associate() needs before
     * linking a receipt to movements the caller was never authorized
     * against. Deliberately not findByIds(): that hydrates (and therefore
     * decrypts) every label/comment/counterparty field, none of which this
     * check looks at. A missing id simply has no entry in the result.
     *
     * @param int[] $ids
     * @return array<int, int> transaction id => account id
     */
    public function findAccountIdsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT id, account_id FROM finance_transactions WHERE id IN ({$placeholders})");
        $stmt->execute(array_values($ids));

        $accountIds = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $accountIds[(int) $row['id']] = (int) $row['account_id'];
        }
        return $accountIds;
    }

    /**
     * @return int[]
     */
    public function findPurgeableIds(int $accountId, string $periodEnd): array
    {
        $stmt = $this->pdo->prepare('SELECT id FROM finance_transactions WHERE account_id = ? AND ' . self::PURGEABLE);
        $stmt->execute([$accountId, $periodEnd, $periodEnd]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Task\PurgeOldMovementsHandler purges one scout year at a time (per
     * account) rather than a day-based cutoff — see
     * Repository\FiscalYearRepository::findOldestWithPurgeableMovements().
     */
    public function deletePurgeable(int $accountId, string $periodEnd): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM finance_transactions WHERE account_id = ? AND ' . self::PURGEABLE);
        $stmt->execute([$accountId, $periodEnd, $periodEnd]);
        return $stmt->rowCount();
    }

    /**
     * The accounts still holding movements imported under a key made up
     * from the line's text (`bnp-…`), which no import writes any more
     * (issue #2073) — Task\RemoveFallbackKeyMovementsHandler.
     *
     * @return list<int>
     */
    public function accountIdsWithFallbackKeys(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT account_id FROM finance_transactions'
            . " WHERE source = ? AND bank_reference LIKE 'bnp-%' ORDER BY account_id"
        );
        $stmt->execute([Transaction::SOURCE_IMPORT]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Those movements of one account, locked in ascending id order — the
     * same order as lockPurgeable(), and after the account's
     * receivables like every other path. SQLite has one writer at a time.
     *
     * @return list<int>
     */
    public function lockFallbackKeyIds(int $accountId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM finance_transactions'
            . " WHERE account_id = ? AND source = ? AND bank_reference LIKE 'bnp-%' ORDER BY id ASC"
            . ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE')
        );
        $stmt->execute([$accountId, Transaction::SOURCE_IMPORT]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Deletes one movement. What points at it — its receipts' joins, their
     * proposals, its allocations — goes with it by foreign key: a receipt
     * held by nothing else is a pending one again, its file untouched.
     */
    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM finance_transactions WHERE id = ?')->execute([$id]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Transaction
    {
        return new Transaction(
            id: (int) $row['id'],
            accountId: (int) $row['account_id'],
            fiscalYearId: (int) $row['fiscal_year_id'],
            bankReference: $row['bank_reference'] !== null ? (string) $row['bank_reference'] : null,
            transactionDate: (string) $row['transaction_date'],
            label: $this->encryption->decrypt($row['label'], 'finance_transactions.label'),
            amount: (float) $row['amount'],
            categoryId: $row['category_id'] !== null ? (int) $row['category_id'] : null,
            comment: $row['comment'] !== null
                ? $this->decryptOrLegacyPlaintext((string) $row['comment'], 'finance_transactions.comment')
                : null,
            source: (string) $row['source'],
            importedAt: $row['imported_at'] !== null ? (string) $row['imported_at'] : null,
            counterpartyName: $row['counterparty_name'] !== null
                ? $this->encryption->decrypt($row['counterparty_name'], 'finance_transactions.counterparty_name')
                : null,
            counterpartyAccount: $row['counterparty_account'] !== null
                ? $this->encryption->decrypt($row['counterparty_account'], 'finance_transactions.counterparty_account')
                : null,
            extraDetails: $row['extra_details'] !== null
                ? $this->encryption->decrypt($row['extra_details'], 'finance_transactions.extra_details')
                : null,
            categorySource: $row['category_source'] !== null ? (string) $row['category_source'] : null,
            structuredCommunication: isset($row['structured_communication'])
                ? $this->encryption->decrypt(
                    $row['structured_communication'],
                    'finance_transactions.structured_communication'
                )
                : null,
            notAReceivableAt: isset($row['not_a_receivable_at']) ? (string) $row['not_a_receivable_at'] : null
        );
    }

    /**
     * comment was a plain TEXT column before this module started
     * encrypting it — an existing row from before that change holds real
     * plaintext, which is not valid ciphertext and would otherwise throw
     * DecryptionException on every read. Falls back to the raw stored
     * value in that case rather than ever crashing a page over it; a
     * one-time re-encryption pass (documented alongside the migration,
     * not code the app runs itself) converts these at rest so this
     * fallback becomes a dead path in the steady state.
     */
    private function decryptOrLegacyPlaintext(string $value, string $context): string
    {
        try {
            return $this->encryption->decrypt($value, $context);
        } catch (DecryptionException) {
            return $value;
        }
    }
}
