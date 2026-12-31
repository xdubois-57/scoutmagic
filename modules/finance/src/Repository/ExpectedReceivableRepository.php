<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

use Core\Database\ConstraintViolation;
use Core\Database\TransactionScope;
use Core\Security\EncryptionService;
use Modules\Finance\Api\CommunicationAlreadyIssued;

class ExpectedReceivableRepository
{
    /** Whether the transaction open on the connection is the READ COMMITTED one this repository opened. */
    private bool $readCommittedOpen = false;

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * Whether this canonical communication was ever given to a receivable of
     * this site — deleted ones included (issue #2201). The receivables are
     * read beside the registry: those raised before it existed are in it
     * once Task\IndexCommunicationsHandler has run.
     */
    public function communicationExists(string $communication): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM finance_issued_communications WHERE communication = ?'
            . ' UNION ALL SELECT 1 FROM finance_expected_receivables WHERE communication = ?'
        );
        $stmt->execute([$communication, $communication]);
        return $stmt->fetch() !== false;
    }

    /**
     * Whether the site may make this communication up: never given to a
     * receivable, and carried by no bank movement on file — whatever its
     * account, its year and its direction (issue #2201). Such a movement
     * answers somebody else's request, and would settle this one.
     */
    public function mayBeGenerated(string $communication): bool
    {
        if ($this->communicationExists($communication)) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT 1 FROM finance_movement_communications WHERE communication_index = ?');
        $stmt->execute([TransactionRepository::communicationIndex($this->encryption, $communication)]);

        return $stmt->fetch() === false;
    }

    /**
     * Gives $communication to a receivable, for ever. The registry's unique
     * key settles two creations at once: the second waits for the first to
     * commit, then is refused.
     *
     * @throws CommunicationAlreadyIssued
     */
    private function reserveCommunication(string $communication): void
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM finance_expected_receivables WHERE communication = ?');
        $stmt->execute([$communication]);
        $taken = $stmt->fetch() !== false;

        if (!$taken) {
            try {
                $this->register($communication, date('Y-m-d H:i:s'));
            } catch (\PDOException $e) {
                if (!ConstraintViolation::isDuplicateKey($e)) {
                    throw $e;
                }
                $taken = true;
            }
        }
        if ($taken) {
            throw new CommunicationAlreadyIssued(
                'Cette communication a déjà été attribuée par ce site à une autre demande de paiement : '
                . 'elle ne peut pas servir deux fois.'
            );
        }
    }

    private function register(string $communication, string $at): void
    {
        $this->pdo->prepare('INSERT INTO finance_issued_communications (communication, first_issued_at) VALUES (?, ?)')
            ->execute([$communication, $at]);
    }

    /**
     * Enters in the registry the communications of the receivables that are
     * not in it, each at the date of its first receivable.
     *
     * @return int how many were added
     */
    public function registerExistingCommunications(): int
    {
        $missing = $this->pdo->query(
            'SELECT r.communication, MIN(r.created_at) AS first_at FROM finance_expected_receivables r'
            . ' LEFT JOIN finance_issued_communications i ON i.communication = r.communication'
            . ' WHERE i.communication IS NULL GROUP BY r.communication'
        );

        return $this->registerAll($missing !== false ? $missing->fetchAll(\PDO::FETCH_ASSOC) : []);
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function registerAll(array $rows): int
    {
        $added = 0;
        foreach ($rows as $row) {
            try {
                $this->register((string) $row['communication'], (string) $row['first_at']);
                $added++;
            } catch (\PDOException $e) {
                // Entered meanwhile by somebody else: it is there.
                if (!ConstraintViolation::isDuplicateKey($e)) {
                    throw $e;
                }
            }
        }

        return $added;
    }

    /**
     * The receivables that share their communication with another — possible
     * only for those raised before the registry (issue #2201). Nothing
     * renumbers them.
     *
     * @return list<list<int>> the ids, one list per shared communication
     */
    public function findSharedCommunications(): array
    {
        $rows = $this->pdo->query(
            'SELECT communication, id FROM finance_expected_receivables WHERE communication IN ('
            . 'SELECT communication FROM finance_expected_receivables GROUP BY communication HAVING COUNT(*) > 1'
            . ') ORDER BY id ASC'
        );
        $shared = [];
        foreach ($rows !== false ? $rows->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
            $shared[(string) $row['communication']][] = (int) $row['id'];
        }

        return array_values($shared);
    }

    /**
     * The receivable this communication is for, or null.
     *
     * **The input is re-canonicalised before the WHERE**, and that is the
     * whole difficulty. The column stores the issued form,
     * `+++NNN/NNNN/NNNNN+++`, while a human checking a payment types or
     * pastes whatever their bank showed them: twelve bare digits, the
     * `***…***` variant, a copy with stray spaces. Comparing the raw
     * input would find nothing for every one of those, silently — the
     * lookup would simply answer "unknown" and the person would conclude
     * the payment is not expected.
     *
     * Twelve digits in, canonical form out, one exact match: no LIKE, no
     * collation surprise, and the unique communication stays the key.
     * A value that is not twelve digits cannot match anything issued, so
     * it short-circuits rather than running a query that cannot succeed.
     */
    public function findByCommunication(string $communication): ?ExpectedReceivable
    {
        $digits = preg_replace('/\D/', '', $communication) ?? '';
        if (strlen($digits) !== 12) {
            return null;
        }

        $canonical = '+++' . substr($digits, 0, 3) . '/' . substr($digits, 3, 4) . '/' . substr($digits, 7, 5) . '+++';

        $stmt = $this->pdo->prepare('SELECT * FROM finance_expected_receivables WHERE communication = ?');
        $stmt->execute([$canonical]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * The one insertion of a receivable: its communication is reserved in
     * the same transaction, whoever creates it (issue #2201).
     *
     * @throws CommunicationAlreadyIssued when it already belongs to a
     *         receivable, deleted ones included
     */
    public function create(
        string $sourceModule,
        int $sourceReferenceId,
        int $accountId,
        int $amountDueCents,
        string $communication,
        ?string $label,
        ?int $memberId = null,
        ?int $categoryId = null
    ): int {
        return TransactionScope::run($this->pdo, function () use (
            $sourceModule,
            $sourceReferenceId,
            $accountId,
            $amountDueCents,
            $communication,
            $label,
            $memberId,
            $categoryId
        ): int {
            $this->reserveCommunication($communication);

            return $this->insertRow(
                $sourceModule,
                $sourceReferenceId,
                $accountId,
                $amountDueCents,
                $communication,
                $label,
                $memberId,
                $categoryId
            );
        });
    }

    private function insertRow(
        string $sourceModule,
        int $sourceReferenceId,
        int $accountId,
        int $amountDueCents,
        string $communication,
        ?string $label,
        ?int $memberId,
        ?int $categoryId
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO finance_expected_receivables (source_module, source_reference_id, account_id, '
                . 'amount_due_cents, communication, label_encrypted, member_id, category_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $sourceModule,
            $sourceReferenceId,
            $accountId,
            $amountDueCents,
            $communication,
            $label !== null ? $this->encryption->encrypt($label, 'finance_expected_receivables.label') : null,
            $memberId,
            $categoryId,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Every receivable naming one of these members — what the member's
     * own page and the home banner read, in one query rather than one
     * per child.
     *
     * @param int[] $memberIds
     * @return ExpectedReceivable[]
     */
    public function findByMemberIds(array $memberIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $memberIds)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM finance_expected_receivables WHERE member_id IN ($placeholders) ORDER BY id ASC"
        );
        $stmt->execute($ids);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The receivables a set of source instances owns, keyed by
     * source_reference_id — a campaign reads a few hundred of its rows'
     * receivables at once and must not query per line.
     *
     * @param int[] $sourceReferenceIds
     * @return array<int, ExpectedReceivable>
     */
    public function findBySourceReferenceIds(string $sourceModule, array $sourceReferenceIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $sourceReferenceIds)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM finance_expected_receivables WHERE source_module = ? AND source_reference_id IN "
                . "($placeholders) ORDER BY id ASC"
        );
        $stmt->execute(array_merge([$sourceModule], $ids));

        $byReference = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $receivable = $this->hydrate($row);
            $byReference[$receivable->sourceReferenceId] = $receivable;
        }

        return $byReference;
    }

    /**
     * Changes what a receivable expects, keeping its communication.
     *
     * Deleting and recreating would mint a new communication and orphan
     * every transfer the payer already made against the old one — the
     * amount has to move in place.
     */
    public function updateAmount(int $id, int $amountDueCents): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE finance_expected_receivables SET amount_due_cents = ? WHERE id = ?'
        );
        $stmt->execute([$amountDueCents, $id]);
    }

    /**
     * Runs $work in a database transaction holding this receivable's row
     * (`SELECT … FOR UPDATE`), and commits what it wrote — or rolls all of
     * it back when it throws.
     *
     * What a person's refund decision reads and writes under
     * (Service\ReceivableAllocationService::refundFromCandidate()): the
     * surplus it checks against cannot shrink between the check and the
     * write, because a second decision on the same receivable waits for
     * the first one to commit. A person's payment attached or detached
     * (paymentFromCandidate(), detachPayment()) takes it too, first, in
     * the same order, and so does every allocation a person or the
     * automatic pass writes (issue #1118). Joins a transaction already open on the
     * connection rather than nesting one. SQLite, the ordinary test
     * engine, serialises writers on its own and has no `FOR UPDATE`.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withReceivableLocked(int $id, callable $work): mixed
    {
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->beginReadCommitted();
        }

        try {
            if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                $lock = $this->pdo->prepare('SELECT id FROM finance_expected_receivables WHERE id = ? FOR UPDATE');
                $lock->execute([$id]);
                $lock->fetchAll();
            }

            $result = $work();
            if ($ownTransaction) {
                $this->endOwnTransaction(true);
            }

            return $result;
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $this->endOwnTransaction(false);
            }
            throw $e;
        }
    }

    /**
     * $work holding every receivable of one account, in ascending id order,
     * in one statement (issue #1442) — what Task\PurgeOldMovementsHandler
     * takes before reading what a fiscal year's movements paid, so that no
     * gesture can change an allocation between that read and the freeze.
     * The same order as withReceivablesLocked() — receivables before any
     * movement, ascending — with one `SELECT … ORDER BY id FOR UPDATE`
     * rather than one nested call per receivable, which an account of a
     * few hundred campaign lines would turn into as many stack frames.
     * Opens its own transaction at READ COMMITTED (or joins the one open),
     * commits what $work wrote, rolls all of it back when it throws.
     *
     * $work receives the ids it holds: a receivable created after the lock
     * is not among them, and nothing done under it may write one (issue
     * #1442) — that receivable's own gesture may hold it while waiting on
     * a movement the caller holds, and the two would wait on each other.
     *
     * @template T
     * @param callable(list<int>): T $work
     * @return T
     */
    public function withAccountReceivablesLocked(int $accountId, callable $work): mixed
    {
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->beginReadCommitted();
        }

        try {
            $lock = $this->pdo->prepare(
                'SELECT id FROM finance_expected_receivables WHERE account_id = ? ORDER BY id ASC'
                . ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '')
            );
            $lock->execute([$accountId]);
            $locked = array_map('intval', $lock->fetchAll(\PDO::FETCH_COLUMN));

            $result = $work($locked);
            if ($ownTransaction) {
                $this->endOwnTransaction(true);
            }

            return $result;
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $this->endOwnTransaction(false);
            }
            throw $e;
        }
    }

    /**
     * withReceivableLocked() over several receivables, taken in ascending
     * id order inside one transaction (issue #1118) — « Répartir » and a
     * surplus moved to another receivable hold every receivable they
     * write before the movement, the order every other gesture takes, so
     * two of them never wait on each other in a circle.
     *
     * @template T
     * @param int[] $ids
     * @param callable(): T $work
     * @return T
     */
    public function withReceivablesLocked(array $ids, callable $work): mixed
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        if ($ids === []) {
            return $this->inTransaction($work);
        }

        $first = array_shift($ids);

        return $this->withReceivableLocked(
            $first,
            fn (): mixed => $this->withReceivablesLocked($ids, $work)
        );
    }

    /**
     * Opens a transaction that reads what is committed, not a snapshot
     * (issue #1118).
     *
     * Under the engine's default, REPEATABLE READ, the first plain read
     * of a transaction fixes what every later one sees. A writer that
     * waits on a movement's lock would then resume and still count the
     * allocations as they stood before it waited, missing the very
     * write it waited for, and give the movement away twice. READ
     * COMMITTED makes each read after a lock see what the lock's previous
     * holder committed — the guarantee the locks exist for. Set for the
     * next transaction only; SQLite serialises writers and has no such
     * level.
     */
    private function beginReadCommitted(): void
    {
        if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        $this->pdo->beginTransaction();
        $this->readCommittedOpen = true;
    }

    /** Commit or roll back the transaction beginReadCommitted() opened. */
    private function endOwnTransaction(bool $commit): void
    {
        $this->readCommittedOpen = false;
        $commit ? $this->pdo->commit() : $this->pdo->rollBack();
    }

    /**
     * Whether a plain read here sees what other connections committed
     * (issue #1118): outside any transaction, inside one this repository
     * opened at READ COMMITTED, or on SQLite. False inside a transaction
     * somebody else opened — a campaign imported, a module creating its
     * receivable in its own TransactionScope — whose REPEATABLE READ
     * snapshot a lock does not refresh: the reads under the lock must
     * then be locking reads (ReceivableAllocationRepository's `$current`).
     */
    public function seesCommittedWrites(): bool
    {
        return $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
            || !$this->pdo->inTransaction()
            || $this->readCommittedOpen;
    }

    /**
     * $work in a transaction of its own, or in the one already open.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function inTransaction(callable $work): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $work();
        }

        $this->beginReadCommitted();
        try {
            $result = $work();
            $this->endOwnTransaction(true);

            return $result;
        } catch (\Throwable $e) {
            $this->endOwnTransaction(false);
            throw $e;
        }
    }

    /**
     * The twelve digits of every receivable's communication on one
     * account, as a set — what tells a communication that names one of
     * this account's receivables from any other twelve-digit run a bank
     * text happens to carry (a SEPA reference, an invoice number, the
     * communication of a receivable on another account). Reads the one
     * column, decrypts nothing.
     *
     * @return array<string, true>
     */
    public function findCommunicationDigitsByAccountId(int $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT communication FROM finance_expected_receivables WHERE account_id = ?');
        $stmt->execute([$accountId]);

        $digits = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $communication) {
            $digits[preg_replace('/\D+/', '', (string) $communication) ?? ''] = true;
        }

        return $digits;
    }

    /**
     * @param bool $current what is committed now rather than what the
     *     transaction's snapshot holds (issue #1118) — a shared locking read,
     *     for a REPEATABLE READ transaction opened elsewhere that reads the
     *     amount due under the receivable's lock (seesCommittedWrites())
     */
    public function findById(int $id, bool $current = false): ?ExpectedReceivable
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM finance_expected_receivables WHERE id = ?'
            . ($current && $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' LOCK IN SHARE MODE' : '')
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * @return ExpectedReceivable[]
     */
    public function findBySource(string $sourceModule, int $sourceReferenceId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM finance_expected_receivables WHERE source_module = ? AND source_reference_id = ? ORDER BY '
                . 'id ASC'
        );
        $stmt->execute([$sourceModule, $sourceReferenceId]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * All receivables for a source module, grouped by source_reference_id
     * — used by the « Contrôle des créances » reconciliation page (level 2:
     * one group per source instance).
     *
     * @return ExpectedReceivable[]
     */
    public function findAllByModule(string $sourceModule): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM finance_expected_receivables WHERE source_module = ? ORDER BY source_reference_id ASC, id '
                . 'ASC'
        );
        $stmt->execute([$sourceModule]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Distinct source modules with at least one receivable — level 1 of
     * the reconciliation page's accordion.
     *
     * @return string[]
     */
    public function findDistinctSourceModules(): array
    {
        $stmt = $this->pdo->query('SELECT DISTINCT source_module FROM finance_expected_receivables ORDER BY '
            . 'source_module ASC');
        return $stmt !== false ? array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)) : [];
    }

    /**
     * Their communications stay in the registry: a payer may still use one
     * (issue #2201). Entered here first when they predate it.
     *
     * @return int How many rows were deleted.
     */
    public function deleteBySource(string $sourceModule, int $sourceReferenceId): int
    {
        return TransactionScope::run($this->pdo, function () use ($sourceModule, $sourceReferenceId): int {
            $missing = $this->pdo->prepare(
                'SELECT r.communication, MIN(r.created_at) AS first_at FROM finance_expected_receivables r'
                . ' LEFT JOIN finance_issued_communications i ON i.communication = r.communication'
                . ' WHERE i.communication IS NULL AND r.source_module = ? AND r.source_reference_id = ?'
                . ' GROUP BY r.communication'
            );
            $missing->execute([$sourceModule, $sourceReferenceId]);
            $this->registerAll($missing->fetchAll(\PDO::FETCH_ASSOC));

            $stmt = $this->pdo->prepare('DELETE FROM finance_expected_receivables WHERE source_module = ? AND '
                . 'source_reference_id = ?');
            $stmt->execute([$sourceModule, $sourceReferenceId]);

            return $stmt->rowCount();
        });
    }

    /**
     * @param int[] $ids
     * @return ExpectedReceivable[]
     */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT * FROM finance_expected_receivables WHERE id IN ($placeholders) ORDER "
            . "BY id ASC");
        $stmt->execute($ids);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Every receivable booked against an account — what the automatic
     * matching pass iterates over once per account, rather than once per
     * source module.
     *
     * @return ExpectedReceivable[]
     */
    public function findByAccountId(int $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_expected_receivables WHERE account_id = ? ORDER BY id ASC');
        $stmt->execute([$accountId]);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** Names the member who owes a receivable raised without one. */
    public function setMember(int $id, int $memberId): void
    {
        $stmt = $this->pdo->prepare('UPDATE finance_expected_receivables SET member_id = ? WHERE id = ?');
        $stmt->execute([$memberId, $id]);
    }

    /**
     * Marks a receivable abandoned, or lifts the abandon ($at === null).
     *
     * The timestamp comes from PHP rather than NOW(): the test database
     * is SQLite, whose CURRENT_TIMESTAMP is UTC while the rest of the
     * application is on Europe/Brussels
     * (docs/module-development.md § Timestamps).
     */
    public function setWaived(int $id, ?string $at, ?int $by): void
    {
        $stmt = $this->pdo->prepare('UPDATE finance_expected_receivables SET waived_at = ?, waived_by = ? WHERE id = '
            . '?');
        $stmt->execute([$at, $by, $id]);
    }

    /**
     * Records — or withdraws — the decision that the surplus on this
     * receivable is owed back. Never records that it HAS been paid back:
     * that is read from the refund allocations, because the debit
     * leaving the account is what makes a refund real.
     */
    public function setRefundRequested(int $id, ?string $at, ?int $by): void
    {
        $stmt = $this->pdo->prepare('UPDATE finance_expected_receivables SET refund_requested_at = ?, '
            . 'refund_requested_by = ? WHERE id = ?');
        $stmt->execute([$at, $by, $id]);
    }

    /**
     * Adds to a receivable what movements about to be purged contributed
     * to it — settled, arrived without being absorbed, refunded (issue
     * #1442, Service\ReceivableAllocationService::sharesToFreeze()) — called by
     * Task\PurgeOldMovementsHandler inside the transaction that deletes
     * the movements, before `fk_fra_transaction` cascades. An increment,
     * never an assignment: a receivable paid in two instalments across two
     * fiscal years is frozen twice, one year at a time.
     */
    public function addPurgedAllocations(
        int $id,
        int $allocatedCents,
        int $surplusCents,
        int $refundedCents,
        int $heldSurplusCents = 0,
        int $unvouchedCents = 0
    ): void {
        $stmt = $this->pdo->prepare(
            // First: MySQL evaluates SET left to right, and the fallback reads the old totals.
            'UPDATE finance_expected_receivables SET '
            . 'purged_unvouched_cents = '
            . 'COALESCE(purged_unvouched_cents, purged_allocated_cents + purged_surplus_cents) + ?, '
            . 'purged_allocated_cents = purged_allocated_cents + ?, '
            . 'purged_surplus_cents = purged_surplus_cents + ?, '
            . 'purged_refunded_cents = purged_refunded_cents + ?, '
            . 'purged_held_surplus_cents = purged_held_surplus_cents + ? WHERE id = ?'
        );
        $stmt->execute([$unvouchedCents, $allocatedCents, $surplusCents, $refundedCents, $heldSurplusCents, $id]);
    }

    /**
     * Rewrites how a receivable's frozen money splits between absorbed and
     * surplus (issue #1442) — Service\ReceivableAllocationService::
     * absorbFrozenSurplus(), under the receivable's lock, when its amount
     * moved after a purge. The two always add up to what they did before;
     * the frozen refunds are not touched.
     */
    public function setPurgedSplit(int $id, int $allocatedCents, int $surplusCents): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE finance_expected_receivables SET purged_allocated_cents = ?, purged_surplus_cents = ? WHERE id = ?'
        );
        $stmt->execute([$allocatedCents, $surplusCents, $id]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): ExpectedReceivable
    {
        return new ExpectedReceivable(
            id: (int) $row['id'],
            sourceModule: (string) $row['source_module'],
            sourceReferenceId: (int) $row['source_reference_id'],
            accountId: (int) $row['account_id'],
            amountDueCents: (int) $row['amount_due_cents'],
            communication: (string) $row['communication'],
            label: $row['label_encrypted'] !== null
                ? $this->encryption->decrypt($row['label_encrypted'], 'finance_expected_receivables.label')
                : null,
            createdAt: (string) $row['created_at'],
            memberId: isset($row['member_id']) ? (int) $row['member_id'] : null,
            waivedAt: isset($row['waived_at']) ? (string) $row['waived_at'] : null,
            waivedBy: isset($row['waived_by']) ? (int) $row['waived_by'] : null,
            refundRequestedAt: isset($row['refund_requested_at']) ? (string) $row['refund_requested_at'] : null,
            refundRequestedBy: isset($row['refund_requested_by']) ? (int) $row['refund_requested_by'] : null,
            categoryId: isset($row['category_id']) ? (int) $row['category_id'] : null,
            purgedAllocatedCents: (int) ($row['purged_allocated_cents'] ?? 0),
            purgedRefundedCents: (int) ($row['purged_refunded_cents'] ?? 0),
            purgedSurplusCents: (int) ($row['purged_surplus_cents'] ?? 0),
            purgedHeldSurplusCents: (int) ($row['purged_held_surplus_cents'] ?? 0),
            // NULL: purged before provenance was kept, so nothing of it is vouched for.
            purgedUnvouchedCents: (int) ($row['purged_unvouched_cents']
                ?? (int) ($row['purged_allocated_cents'] ?? 0) + (int) ($row['purged_surplus_cents'] ?? 0))
        );
    }
}
