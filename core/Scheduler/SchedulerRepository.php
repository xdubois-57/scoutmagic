<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Scheduler;

use Core\Database\AdvisoryLock;
use Core\Database\LikePattern;

class SchedulerRepository
{
    /**
     * How long a row may sit in 'processing' before reclaimAbandoned()
     * treats it as stranded rather than working.
     *
     * Six hours, and the number is chosen from the other end: the longest
     * task this repository ships — a full backup of an installation with
     * its gallery, or an update install — is measured in minutes on a slow
     * shared host, not in hours. The gap between the two is the margin,
     * and it is wide on purpose. Reclaiming a task that is genuinely still
     * running starts a SECOND copy of it beside the first, and for
     * `InstallUpdateHandler` that is two processes copying an extracted
     * archive over the live install at once — the interleaved partial
     * write claimOverdue()'s own docblock exists to describe. Six hours of
     * a frozen chain is a delay; two concurrent installs is a broken site.
     */
    private const RECLAIM_AFTER_HOURS = 6;

    /**
     * How many times a row may be handed back by reclaimAbandoned() before
     * it is given up on and marked 'failed' instead.
     *
     * A row only reaches reclaimAbandoned() once it was STARTED and its
     * pass never came back — releaseNeverStarted() has already returned
     * the rows a dead pass merely reserved. So each reclaim is one run that
     * took its whole process down with it, and without a ceiling the same
     * task kills a pass every RECLAIM_AFTER_HOURS for ever. Three: the
     * first death can be the host (a restart, a one-off memory spike), the
     * second is a pattern, the third ends it — at the cost of eighteen
     * hours of retries, which a task that kills its pass has not earned
     * any sooner.
     */
    public const ABANDON_AFTER_ATTEMPTS = 3;

    public function __construct(private \PDO $pdo)
    {
    }

    public function create(
        string $moduleId,
        string $taskKey,
        string $runAt,
        ?string $payload,
        ?string $reference,
        ?int $requestedByUserAccountId = null
    ): int {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO scheduled_actions (module_id, task_key, run_at, payload, reference, '
                . 'requested_by_user_account_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$moduleId, $taskKey, $runAt, $payload, $reference, $requestedByUserAccountId, $now]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Every LIVE row's (module_id, task_key, reference) triple **and its
     * status**, for SchedulerService's opt-in guard cache — the live set
     * is small (one row per recurring task plus whatever one-shots are
     * queued).
     *
     * `processing` is in it, and that is the whole point: the two guards
     * built on this cache need different answers. A handler re-arming
     * itself must not see its own claimed row (or the chain ends after
     * one run); a caller SEEDING a chain must, or it queues a duplicate
     * of a task that is running right now. See SchedulerService::rearm()
     * and ::seed().
     *
     * @return array<int, array{module_id: string, task_key: string, reference: string|null, status: string}>
     */
    public function findLiveKeys(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT module_id, task_key, reference, status FROM scheduled_actions
             WHERE status IN ('pending', 'processing')"
        );
        $stmt->execute();
        /** @var array<int, array{module_id: string, task_key: string, reference: string|null, status: string}> */
        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Merges keys into one row's payload, keeping what is already there.
     *
     * For a handler recording something it has just created into its own
     * row, so that a reader of the queue — `Core\Maintenance\
     * BackupSafetyNet` — can see what the task depends on. A payload is
     * written once at schedule time, and a task that creates its own
     * safety net has nothing to declare until it has created it.
     *
     * Read-modify-write in PHP rather than a JSON function: MySQL and
     * MariaDB do not spell those identically, and a merge that works on
     * one engine and not the other is the failure `docs/quality-pipeline.md`
     * describes. The row is `processing` and owned by the pass doing the
     * writing, so there is no second writer to race with.
     *
     * @param array<string, mixed> $extra
     */
    public function rememberInPayload(int $id, array $extra): void
    {
        $stmt = $this->pdo->prepare('SELECT payload FROM scheduled_actions WHERE id = ?');
        $stmt->execute([$id]);
        $current = $stmt->fetchColumn();

        $decoded = is_string($current) ? json_decode($current, true) : null;
        $merged = json_encode(array_merge(is_array($decoded) ? $decoded : [], $extra));
        if ($merged === false) {
            return;
        }

        $update = $this->pdo->prepare('UPDATE scheduled_actions SET payload = ? WHERE id = ?');
        $update->execute([$merged, $id]);
    }

    /**
     * The decoded payload of every LIVE row — queued or running.
     *
     * For callers that need to know whether anything still in the queue
     * refers to a thing they are about to destroy. The one today is
     * `Core\Maintenance\BackupSafetyNet`: an `auto_update` backup is the
     * only thing an automatic rollback can start from, and deleting it
     * while the install that took it is still running removes the net at
     * the exact moment it is holding something.
     *
     * Payloads rather than a targeted query, and read in PHP rather than
     * with `JSON_EXTRACT`: the live set is a handful of rows by
     * construction (one per recurring chain plus whatever one-shots are
     * queued), and the two engines this project supports do not spell
     * JSON path lookups identically — see `docs/quality-pipeline.md` on
     * what only one of them accepts. A row whose payload is absent or
     * unreadable yields an empty array rather than being skipped, so a
     * caller counting references never mistakes "could not read" for
     * "does not refer".
     *
     * @return array<int, array{module_id: string, task_key: string, payload: array<string, mixed>}>
     */
    public function findLivePayloads(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT module_id, task_key, payload FROM scheduled_actions
             WHERE status IN ('pending', 'processing')"
        );
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $decoded = is_string($row['payload'] ?? null) ? json_decode((string) $row['payload'], true) : null;
            $rows[] = [
                'module_id' => (string) $row['module_id'],
                'task_key' => (string) $row['task_key'],
                'payload' => is_array($decoded) ? $decoded : [],
            ];
        }

        return $rows;
    }

    /**
     * Inserts a row for this task unless one is already queued or running,
     * whatever its reference — the atomic « one at a time » a destructive
     * operation needs (issue #753: a second restore while the first is
     * pending or running). Returns the new id, or null when it did not
     * insert.
     *
     * **The check and the insert are one step for every other caller**, which
     * a SELECT then an INSERT is not: two requests can both see nothing and
     * both insert. A named lock per task is held across the two
     * ({@see AdvisoryLock}, timeout 0), so a second caller arriving while the
     * first is between them is refused rather than queued — it is exactly the
     * caller that would have found a live row a moment later.
     *
     * **Any reference counts**, NULL included: rows queued before this
     * existed carry none, and must not become invisible to the guard during
     * an upgrade.
     */
    public function createUnlessLive(
        string $moduleId,
        string $taskKey,
        string $runAt,
        ?string $payload,
        ?string $reference,
        ?int $requestedByUserAccountId = null
    ): ?int {
        $lock = 'scheduler_one_live:' . $moduleId . ':' . $taskKey;
        if (!AdvisoryLock::acquire($this->pdo, $lock)) {
            return null;
        }

        try {
            if ($this->hasLiveForTask($moduleId, $taskKey)) {
                return null;
            }

            return $this->create($moduleId, $taskKey, $runAt, $payload, $reference, $requestedByUserAccountId);
        } finally {
            AdvisoryLock::release($this->pdo, $lock);
        }
    }

    /**
     * Whether any row of this task is queued or running, whatever its
     * reference.
     */
    public function hasLiveForTask(string $moduleId, string $taskKey): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM scheduled_actions
             WHERE module_id = ? AND task_key = ? AND status IN ('pending', 'processing') LIMIT 1"
        );
        $stmt->execute([$moduleId, $taskKey]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Whether this chain is alive: a row of it is queued or running.
     *
     * The twin of findByModuleAndKey() for a caller that seeds rather
     * than re-arms — see SchedulerService::seed().
     */
    public function hasLive(string $moduleId, string $taskKey, string $reference): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM scheduled_actions
             WHERE module_id = ? AND task_key = ? AND reference = ?
               AND status IN ('pending', 'processing') LIMIT 1"
        );
        $stmt->execute([$moduleId, $taskKey, $reference]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Whether a BATCHED chain is alive, matched on the start of its
     * reference rather than the whole of it.
     *
     * hasLive() above answers for a chain whose rows all carry the same
     * reference. A batched hand-over does not work that way: its first
     * row is `<what>`, and each continuation `<what>:<cursor>`, precisely
     * so that re-running one batch cannot queue the same batch twice. The
     * whole of it is still ONE hand-over, and asking hasLive() about the
     * first row alone answers "no" the moment batch one is done — which
     * is how a caller polling every hour starts a second copy of a
     * hand-over that is merely halfway through.
     *
     * The prefix is matched literally: LIKE metacharacters in it are
     * escaped, so a reference is never read as a pattern.
     *
     * **`!`, not a backslash**, and the difference is not stylistic: a
     * backslash escape character has to be written `ESCAPE '\\'` in the
     * SQL text, and MySQL reads the backslash inside that literal as
     * escaping the closing quote — a syntax error, on every real
     * installation. SQLite does not, so a test suite backed by SQLite
     * calls this happily and says nothing. `Core\Database\LikePattern`
     * carries that choice for every repository; see the MySQL-backed test
     * beside this method.
     */
    public function hasLiveStartingWith(string $moduleId, string $taskKey, string $prefix): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM scheduled_actions
             WHERE module_id = ? AND task_key = ? AND reference LIKE ?" . LikePattern::ESCAPE . "
               AND status IN ('pending', 'processing') LIMIT 1"
        );
        $stmt->execute([$moduleId, $taskKey, LikePattern::startsWith($prefix)]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Collapse a chain back to a single queued row, keeping the one that
     * runs first.
     *
     * Rows sharing a (module, task, reference) triple ARE the same chain
     * — that is what a reference means — so a second queued copy is a
     * duplicate run and nothing else. Deleting rather than letting them
     * drain: an installation that accumulated sixteen thousand of them
     * would otherwise spend days running no-ops and writing a journal
     * line for each.
     *
     * @return int how many duplicates were removed
     */
    public function collapsePending(string $moduleId, string $taskKey, string $reference): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM scheduled_actions
             WHERE module_id = ? AND task_key = ? AND reference = ? AND status = 'pending'
             ORDER BY run_at ASC, id ASC"
        );
        $stmt->execute([$moduleId, $taskKey, $reference]);
        $ids = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        if (count($ids) < 2) {
            return 0;
        }

        // The earliest keeps the chain's own cadence: dropping it and
        // keeping a later copy would silently postpone the task.
        array_shift($ids);

        $deleted = 0;
        // Deleted one at a time, and only while still `pending`: a pass
        // that claims a row between the SELECT above and the DELETE below
        // must not have it removed from under it.
        $delete = $this->pdo->prepare("DELETE FROM scheduled_actions WHERE id = ? AND status = 'pending'");
        foreach ($ids as $id) {
            $delete->execute([(int) $id]);
            $deleted += $delete->rowCount();
        }

        return $deleted;
    }

    /**
     * Brings a chain's QUEUED row forward to $runAt — never later, never a
     * row of its own, never a row already claimed: a `processing` row is
     * running and will re-arm itself. One statement, so a pass that claims
     * the row in between simply finds nothing left to move.
     *
     * @return int how many rows moved (0 when none was queued later than $runAt)
     */
    public function advancePending(string $moduleId, string $taskKey, string $reference, string $runAt): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_actions SET run_at = ?
             WHERE module_id = ? AND task_key = ? AND reference = ? AND status = 'pending' AND run_at > ?"
        );
        $stmt->execute([$runAt, $moduleId, $taskKey, $reference, $runAt]);

        return $stmt->rowCount();
    }

    /**
     * Makes ONE still-queued row due at $runAt under $reference, in a single
     * conditional write (issue #1869): « Installer maintenant » taking over a
     * weekly slot's row turns it into a manual task, so a later preferences
     * save that reconciles the weekly slot no longer moves or cancels it.
     * A row already claimed, or gone, is left alone — 0 says so.
     */
    public function takeOverPending(int $id, string $runAt, ?string $reference): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_actions SET run_at = ?, reference = ? WHERE id = ? AND status = 'pending'"
        );
        $stmt->execute([$runAt, $reference, $id]);

        return $stmt->rowCount();
    }

    /**
     * Cancels ONE row only while it is still queued under $reference, in a
     * single conditional write (issue #1869): a preferences save that read
     * the weekly slot's row must not cancel it once « Installer maintenant »
     * took it over (cleared its reference) or the cron claimed it.
     * 0 says the row was left alone.
     */
    public function cancelPendingUnderReference(int $id, string $reference): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_actions SET status = 'canceled' WHERE id = ? AND status = 'pending' AND reference = ?"
        );
        $stmt->execute([$id, $reference]);

        return $stmt->rowCount();
    }

    /**
     * Every row of a task that is still alive — `pending` or `processing` —
     * however many finished rows the task has accumulated (issue #1869:
     * {@see findByModuleAndTaskKey()} is capped, and finished rows count
     * against that cap).
     *
     * @return list<array<string, mixed>>
     */
    public function findLiveByModuleAndTaskKey(string $moduleId, string $taskKey): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM scheduled_actions WHERE module_id = ? AND task_key = ?
             AND status IN ('pending', 'processing') ORDER BY run_at DESC, id DESC"
        );
        $stmt->execute([$moduleId, $taskKey]);

        return array_values($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM scheduled_actions WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * The newest row of this task that is still ALIVE — `pending` or
     * `processing` — or null.
     *
     * {@see findByModuleAndKey()} answers `pending` only, which is right for
     * a caller asking « is there one waiting in the queue ». It is wrong for
     * a caller asking « is one of these under way at all », because
     * {@see claimOverdue()} flips a row to `processing` before its handler
     * runs: for as long as that handler works, the `pending` question
     * answers no about a task that plainly exists.
     *
     * That gap cost an update (issue #689).
     * `GitHubWebhookService::supersedeQueuedInstall()` asked the `pending`
     * question, so a push landing while `Task\InstallUpdateHandler` was
     * probing GitHub for its artifact replaced nothing: the older install
     * kept its `pending` history row, the newer one queued itself under the
     * same reference, and the older commit could install after the newer.
     *
     * The same `('pending', 'processing')` set {@see hasLive()} uses, and for
     * the same reason — this one hands back the row so the caller can tell
     * the two apart, since a claimed row must not simply be cancelled.
     *
     * @return array<string, mixed>|null
     */
    public function findLiveByModuleAndKey(string $moduleId, string $taskKey, string $reference): ?array
    {
        // `$reference` is REQUIRED, unlike findByModuleAndKey()'s. That one
        // grew a `reference IS NULL` arm for callers that schedule without a
        // reference; this question is only ever asked about a chain that has
        // one, so the arm would be code no caller can reach — and unreachable
        // code in a supersede path is worse than an asymmetry between two
        // methods. Add it back the day something needs it.
        // `created_at DESC, id DESC`, and the second key is not decoration:
        // `created_at` has one-second granularity, so two rows queued in the
        // same second tie — and a tie resolved by whatever the engine feels
        // like returning handed back the OLDER one, which is how a test
        // written for this method caught it. The caller supersedes what this
        // returns, so picking the older of two live installs would supersede
        // the wrong one. Same shape as UpdateHistoryRepository::
        // findInProgress() and findLatestAttempt(), which already tie-break
        // on the id for the same reason.
        $stmt = $this->pdo->prepare(
            "SELECT * FROM scheduled_actions WHERE module_id = ? AND task_key = ? AND reference = ?
               AND status IN ('pending', 'processing') ORDER BY created_at DESC, id DESC LIMIT 1"
        );
        $stmt->execute([$moduleId, $taskKey, $reference]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByModuleAndKey(string $moduleId, string $taskKey, ?string $reference): ?array
    {
        if ($reference !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM scheduled_actions WHERE module_id = ? AND task_key = ? AND reference = ? AND status = '
                    . '? ORDER BY created_at DESC LIMIT 1'
            );
            $stmt->execute([$moduleId, $taskKey, $reference, 'pending']);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM scheduled_actions WHERE module_id = ? AND task_key = ? AND reference IS NULL AND '
                    . 'status = ? ORDER BY created_at DESC LIMIT 1'
            );
            $stmt->execute([$moduleId, $taskKey, 'pending']);
        }
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Every row of a task whose reference falls in [$from, $before[, except
     * the canceled ones, oldest run_at first — for a task whose reference is
     * an ISO date, one period of its schedule. Uncapped (issue #2039): the
     * period bounds the result, and canceled rows, which a caller that
     * re-plans at every save accumulates by the hundred, never count.
     *
     * @return list<array<string, mixed>>
     */
    public function findUncanceledByReferenceRange(
        string $moduleId,
        string $taskKey,
        string $from,
        string $before
    ): array {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM scheduled_actions WHERE module_id = ? AND task_key = ?
             AND reference >= ? AND reference < ? AND status <> 'canceled' ORDER BY run_at ASC, id ASC"
        );
        $stmt->execute([$moduleId, $taskKey, $from, $before]);

        return array_values($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * All scheduled actions for a given module/task key, any status,
     * newest run_at first — for a module's own "planned actions" page (e.g.
     * the SOS module's list of upcoming/past redirect changes), unlike
     * findByModuleAndKey() which only returns a single pending row by
     * reference.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findByModuleAndTaskKey(string $moduleId, string $taskKey, int $limit = 100): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM scheduled_actions WHERE module_id = ? AND task_key = ? ORDER BY run_at DESC LIMIT ?'
        );
        $stmt->bindValue(1, $moduleId);
        $stmt->bindValue(2, $taskKey);
        $stmt->bindValue(3, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Atomically claim overdue tasks for processing — safe under concurrent
     * callers (two crontab passes overlapping, or a pass racing anything
     * else that turns the queue). The previous implementation ran a
     * blanket "SET status = processing WHERE status = pending" UPDATE and
     * then re-SELECTed *every* row currently in 'processing' state — which
     * hands back rows a concurrent call just claimed too, since the SELECT
     * has no way to tell "processing because I just claimed it" from
     * "processing because another caller did a moment ago". Two callers
     * could then both run Task\InstallUpdateHandler for the very same
     * install, each copying the extracted archive over the live install
     * directory at the same time — exactly the kind of interleaved partial
     * write that once left a production site with a route registered in
     * module.json but the controller method it pointed to missing, because
     * one copy's file tree and the other's got interleaved mid-copy.
     *
     * Fixed by claiming one candidate row at a time via its own
     * `WHERE id = ? AND status = 'pending'` UPDATE and checking
     * `rowCount()` — only a row THIS call's UPDATE actually flipped from
     * pending to processing is counted as claimed by it; a row a
     * concurrent caller already flipped a moment earlier simply reports
     * zero affected rows here and is left for that other caller.
     *
     * @return array<int, array<string, mixed>>
     */
    public function claimOverdue(): array
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $candidateStmt = $this->pdo->prepare(
            "SELECT id FROM scheduled_actions WHERE status = 'pending' AND run_at <= ? ORDER BY run_at, id"
        );
        $candidateStmt->execute([$now]);
        $candidateIds = $candidateStmt->fetchAll(\PDO::FETCH_COLUMN);

        if ($candidateIds === []) {
            return [];
        }

        // `claimed_at` is stamped by the claim itself, in the same
        // statement: a row that is 'processing' without knowing since when
        // cannot be told apart from one that is abandoned, which is the
        // whole of what reclaimAbandoned() below has to decide.
        $claimStmt = $this->pdo->prepare(
            "UPDATE scheduled_actions SET status = 'processing', claimed_at = ?"
            . " WHERE id = ? AND status = 'pending'"
        );
        $claimedIds = [];
        foreach ($candidateIds as $id) {
            $claimStmt->execute([$now, (int) $id]);
            if ($claimStmt->rowCount() === 1) {
                $claimedIds[] = (int) $id;
            }
        }

        if ($claimedIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($claimedIds), '?'));
        // In the order they fell due, then of creation (issue #1440): a
        // task that ends the pass leaves the rows after it to the next one,
        // so which rows come after it must not be left to the engine.
        $stmt = $this->pdo->prepare(
            "SELECT * FROM scheduled_actions WHERE id IN ({$placeholders}) ORDER BY run_at, id"
        );
        $stmt->execute($claimedIds);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Record that this claimed row's handler is starting NOW — the moment
     * that separates « reserved by a pass » from « running ».
     *
     * claimOverdue() reserves a whole list at once and SchedulerRunner works
     * through it one row at a time, so `claimed_at` alone cannot say which
     * rows a pass that died had actually reached. This stamp can, and
     * releaseNeverStarted() reads it.
     *
     * Returns whether THIS call stamped it, decided on `rowCount()` under
     * the same `status = 'processing'` guard the claim uses: a row that
     * went back to the pool in the meantime, or was started already, is
     * not this caller's to run.
     */
    public function markStarted(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_actions SET started_at = ?"
            . " WHERE id = ? AND status = 'processing' AND started_at IS NULL"
        );
        $stmt->execute([(new \DateTimeImmutable())->format('Y-m-d H:i:s'), $id]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Hand back to 'pending' every row a previous pass claimed and never
     * started.
     *
     * **Only safe under `CronPassLock`**, and that is the whole argument:
     * with one pass at a time, a row reserved by an earlier pass that is
     * still 'processing' with no `started_at` belongs to a pass that no
     * longer exists — nobody is about to start it. Releasing it at once is
     * what keeps a pass killed in the middle of its list from freezing
     * every task behind the one that killed it for RECLAIM_AFTER_HOURS:
     * the deferred mail drain, the mailbox sync, the reminders.
     *
     * Not an attempt, exactly as release() is not: nothing ran.
     *
     * **A row with no `claimed_at` is left alone**, to reclaimAbandoned()'s
     * slower path. claimOverdue() always stamps it, so a 'processing' row
     * without one was put there by something else — the running task's
     * row re-inserted by startCleanAfterDatabaseReplaced() on a restored
     * schema, a row claimed by a version older than the column — and for
     * those this method cannot know whether they were running.
     *
     * @return list<int> the ids actually released
     */
    public function releaseNeverStarted(): array
    {
        try {
            $candidateStmt = $this->pdo->prepare(
                "SELECT id FROM scheduled_actions"
                . " WHERE status = 'processing' AND claimed_at IS NOT NULL AND started_at IS NULL"
            );
            $candidateStmt->execute();
        } catch (\PDOException $e) {
            // A schema without `started_at` (a backup restored from before
            // it, a migration left half-applied) cannot tell a started row
            // from one that never was: nothing is released here, and
            // reclaimAbandoned()'s slower path still covers every row
            // (#1554 review). The pass itself must go on.
            if (!self::isMissingColumn($e)) {
                throw $e;
            }

            return [];
        }
        $candidateIds = $candidateStmt->fetchAll(\PDO::FETCH_COLUMN);

        $releaseStmt = $this->pdo->prepare(
            "UPDATE scheduled_actions SET status = 'pending', claimed_at = NULL"
            . " WHERE id = ? AND status = 'processing' AND started_at IS NULL"
        );

        $released = [];
        foreach ($candidateIds as $id) {
            $releaseStmt->execute([(int) $id]);
            if ($releaseStmt->rowCount() === 1) {
                $released[] = (int) $id;
            }
        }

        return $released;
    }

    /**
     * Hand a claimed row back to the pending pool, untouched — the counter
     * part of claimOverdue()'s claim.
     *
     * claimOverdue() flips every overdue row to 'processing' in one go,
     * and nothing ever re-claims a 'processing' row (the claim filters on
     * 'pending'). So a caller that stops early — SchedulerRunner running
     * out of its time budget with tasks still queued — MUST release what
     * it claimed and did not run, or those tasks are stranded in
     * 'processing' forever, invisible to every later pass. Releasing is
     * not a failure: attempts is not incremented and last_error is not
     * written, because nothing was attempted.
     */
    public function release(int $id): void
    {
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE scheduled_actions SET status = 'pending', claimed_at = NULL, started_at = NULL"
                . " WHERE id = ? AND status = 'processing'"
            );
            $stmt->execute([$id]);
        } catch (\PDOException $e) {
            // A pass that restored a backup taken before `started_at`
            // existed (see SchedulerRunner::markStarted()) still has to
            // hand back what it did not run (#1554 review).
            if (!self::isMissingColumn($e)) {
                throw $e;
            }
            $stmt = $this->pdo->prepare(
                "UPDATE scheduled_actions SET status = 'pending', claimed_at = NULL"
                . " WHERE id = ? AND status = 'processing'"
            );
            $stmt->execute([$id]);
        }
    }

    /**
     * Whether $e is a statement naming a column this schema does not have:
     * SQLSTATE 42S22 / error 1054 on MySQL and MariaDB, « no such column »
     * on SQLite. The one failure a restored, older schema produces here.
     */
    public static function isMissingColumn(\PDOException $e): bool
    {
        $info = is_array($e->errorInfo) ? $e->errorInfo : [];

        return ($info[0] ?? null) === '42S22'
            || ($info[1] ?? null) === 1054
            || str_contains((string) ($info[2] ?? $e->getMessage()), 'no such column');
    }

    /**
     * The ids that live rows — queued or running — of these tasks name in
     * their payload under $payloadKey (#2148): what a task given up on must
     * leave alone, because another row has taken it over (a deferral, a
     * move handed to the next pass, a retry).
     *
     * @param string[] $taskKeys
     * @return array<int, true>
     */
    public function liveIdsInPayload(string $moduleId, array $taskKeys, string $payloadKey): array
    {
        if ($taskKeys === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($taskKeys), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT payload FROM scheduled_actions WHERE module_id = ? AND task_key IN ({$placeholders})"
                . " AND status IN ('pending', 'processing')"
        );
        $stmt->execute([$moduleId, ...$taskKeys]);

        $ids = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $payload) {
            $decoded = is_string($payload) ? json_decode($payload, true) : null;
            $id = is_array($decoded) ? (int) ($decoded[$payloadKey] ?? 0) : 0;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        return $ids;
    }

    /**
     * Hand back the rows that were claimed and never finished — or, past
     * ABANDON_AFTER_ATTEMPTS, give up on them.
     *
     * A claim has exactly three ways out — done, failed, released — and a
     * handler killed outright takes none of them. The process is gone, so
     * the `finally` that re-arms the chain does not run either: the row
     * stays 'processing', `hasLive()` counts it as a live chain, and
     * `SchedulerService::seed()` therefore never re-seeds. Nothing is
     * logged, nothing fails, and the task simply stops happening — which
     * for a retention purge means data kept past its retention with
     * nothing anywhere saying so.
     *
     * **The threshold is deliberately generous.** A long task is a
     * legitimate reason for a row to sit in 'processing' across several
     * passes — a full backup, an update install — and a reaper that
     * reclaimed one of those would start a second copy of it beside the
     * first, which is worse than the silence it is fixing.
     * `RECLAIM_AFTER_HOURS` is set well beyond the longest task this
     * repository ships rather than close to it. The rows a dead pass
     * reserved without starting do not wait for it: releaseNeverStarted()
     * returns those first.
     *
     * **Each reclaim counts an attempt**, and the one that reaches
     * ABANDON_AFTER_ATTEMPTS marks the row 'failed' rather than 'pending'.
     * The row that was running when its pass died is the likeliest cause
     * of the death, and handing it back without a count let it kill the
     * next pass, and the one after, for ever.
     *
     * `COALESCE(started_at, claimed_at, run_at)`: since when the row has
     * been running, where that is known; since when it has been held,
     * otherwise. A row claimed before `claimed_at` existed carries NULL in
     * both, and `run_at` is the only timestamp such a row has — the wrong
     * question, erring on the side of reclaiming, which is the right
     * direction for rows stranded since before the migration.
     *
     * Each row is handed back under the same `AND status = 'processing'`
     * guard `claimOverdue()` uses, so a pass that reclaims while another
     * finishes the very same task cannot resurrect a row that has just
     * been marked done.
     *
     * @return array<int, array{
     *     id: int, module_id: string, task_key: string, attempts: int, abandoned: bool, payload: ?string
     * }>
     *     the rows actually reclaimed (`abandoned` false) or given up on (`abandoned` true)
     */
    public function reclaimAbandoned(): array
    {
        $threshold = (new \DateTimeImmutable())
            ->sub(new \DateInterval('PT' . self::RECLAIM_AFTER_HOURS . 'H'))
            ->format('Y-m-d H:i:s');

        $hasStartedAt = true;
        try {
            $candidateStmt = $this->pdo->prepare(
                "SELECT id, module_id, task_key, attempts, payload FROM scheduled_actions"
                . " WHERE status = 'processing' AND COALESCE(started_at, claimed_at, run_at) <= ?"
            );
            $candidateStmt->execute([$threshold]);
        } catch (\PDOException $e) {
            // A schema without `started_at` still drains its stranded rows,
            // on the timestamps it has (#1554 review), as release() does.
            if (!self::isMissingColumn($e)) {
                throw $e;
            }
            $hasStartedAt = false;
            $candidateStmt = $this->pdo->prepare(
                "SELECT id, module_id, task_key, attempts, payload FROM scheduled_actions"
                . " WHERE status = 'processing' AND COALESCE(claimed_at, run_at) <= ?"
            );
            $candidateStmt->execute([$threshold]);
        }
        $candidates = $candidateStmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        if ($candidates === []) {
            return [];
        }

        $reclaimStmt = $this->pdo->prepare(
            "UPDATE scheduled_actions SET status = 'pending', attempts = attempts + 1,"
            . ($hasStartedAt ? " claimed_at = NULL, started_at = NULL" : " claimed_at = NULL")
            . " WHERE id = ? AND status = 'processing'"
        );
        $abandonStmt = $this->pdo->prepare(
            "UPDATE scheduled_actions SET status = 'failed', attempts = attempts + 1, last_error = ?,"
            . " claimed_at = NULL"
            . " WHERE id = ? AND status = 'processing'"
        );

        $handled = [];
        foreach ($candidates as $candidate) {
            $attempts = (int) $candidate['attempts'] + 1;
            $abandoned = $attempts >= self::ABANDON_AFTER_ATTEMPTS;

            if ($abandoned) {
                $abandonStmt->execute([
                    "La tâche « {$candidate['task_key']} » a été abandonnée après {$attempts} tentatives "
                        . "infructueuses, la dernière interrompue en même temps que le passage du cron.",
                    (int) $candidate['id'],
                ]);
                $changed = $abandonStmt->rowCount();
            } else {
                $reclaimStmt->execute([(int) $candidate['id']]);
                $changed = $reclaimStmt->rowCount();
            }

            if ($changed === 1) {
                $handled[] = [
                    'id' => (int) $candidate['id'],
                    'module_id' => (string) $candidate['module_id'],
                    'task_key' => (string) $candidate['task_key'],
                    'attempts' => $attempts,
                    'abandoned' => $abandoned,
                    'payload' => $candidate['payload'] !== null ? (string) $candidate['payload'] : null,
                ];
            }
        }

        return $handled;
    }

    /**
     * How many tasks are due right now — the cheap "is there still work?"
     * question, without claiming anything. Counts only 'pending' rows, so a
     * task another process is currently running is not work this one can
     * do. Its production caller was the self-continuation chain, which is
     * gone; what is left is the queue-state assertion the scheduler's own
     * tests make (Tests\Core\Scheduler\SchedulerPassTest).
     */
    public function countOverdue(): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM scheduled_actions WHERE status = 'pending' AND run_at <= ?"
        );
        $stmt->execute([(new \DateTimeImmutable())->format('Y-m-d H:i:s')]);

        return (int) $stmt->fetchColumn();
    }

    public function markDone(int $id): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_actions SET status = 'done', executed_at = ?, claimed_at = NULL WHERE id = ?"
        );
        $stmt->execute([$now, $id]);
    }

    /**
     * `executed_at` is when the run ended, as markDone() writes it: a
     * failed run has an end too, and what reads it — a module's own
     * back-off after repeated failures (#1557 review), the support
     * collectors' `COALESCE(executed_at, run_at)` — needs that moment, not
     * when the run was due.
     */
    public function markFailed(int $id, string $error): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_actions SET status = 'failed', last_error = ?, attempts = attempts + 1,"
            . " executed_at = ?, claimed_at = NULL WHERE id = ?"
        );
        $stmt->execute([$error, $now, $id]);
    }

    public function cancel(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE scheduled_actions SET status = 'canceled' WHERE id = ?"
        );
        $stmt->execute([$id]);
    }

    /**
     * Start the queue of a database that was just put back from a dump
     * from a clean state — the reset shared by the two tasks that replace
     * the database under the pass running them: `Task\RestoreBackupHandler`
     * (#847, part 3) and the automatic rollback of
     * `Task\InstallUpdateHandler` (#1463).
     *
     * A dump is taken in the middle of a pass, so the table it brings back
     * holds rows that were running then and are not running now.
     *
     * - Left `processing`, such a row reads as a live chain to
     *   `SchedulerService::seed()` and is only handed back by
     *   reclaimAbandoned() hours later — then replayed against a database
     *   it was never meant for. Every live row is canceled.
     * - A recurring chain (a row with a reference) is re-armed at once with
     *   one fresh row: same task, same reference, same date, and an empty
     *   payload — what a run carried then (an archive being sent, a cursor)
     *   describes files and rows that are not today's. One row per chain,
     *   even where the dump had a duplicate.
     * - A one-shot row (no reference) is abandoned, never replayed: it may
     *   already have run since the dump was taken — a mailing batch, a
     *   notification — and the journal that recorded it was put back too.
     *   Counted per task in the result.
     * - **The running task is not re-armed**, under any reference: it is
     *   the one doing the replacing, still running. A queued update
     *   install re-armed with an empty payload would be a row with nothing
     *   to install.
     * - **Its own row keeps its id, still running.** The scheduler marks it
     *   done by that id once the handler returns. Where the dump holds the
     *   id, it is canceled like any other live row and marked done after;
     *   where the id was free in the dump (the row was created after it),
     *   it is re-inserted `processing` before any chain is re-armed — a
     *   re-armed chain that took the id would be marked done without ever
     *   running. Re-inserted without `claimed_at`, which releaseNeverStarted()
     *   leaves alone for that reason.
     *
     * Long-standing columns only: this runs on the restored schema, which
     * can predate the latest scheduler columns, before any migration.
     *
     * @return array{cancelled: int, rearmed: int, abandoned: array<string, int>}
     *     rows canceled (the running task's own row excepted), chains
     *     re-armed, and the one-shot rows abandoned as "module/task" => count
     */
    public function startCleanAfterDatabaseReplaced(
        int $runningTaskId,
        string $runningModuleId,
        string $runningTaskKey
    ): array {
        $stmt = $this->pdo->query(
            "SELECT id, module_id, task_key, reference, run_at FROM scheduled_actions
             WHERE status IN ('pending', 'processing') ORDER BY id"
        );
        $live = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];

        $cancelled = 0;
        $chains = [];
        $abandoned = [];
        foreach ($live as $row) {
            $ownTask = $row['module_id'] === $runningModuleId && $row['task_key'] === $runningTaskKey;
            if ($ownTask && (int) $row['id'] === $runningTaskId) {
                continue;
            }
            $cancelled++;
            $key = $row['module_id'] . '/' . $row['task_key'];
            if ($row['reference'] !== null && !$ownTask) {
                $chains[$key . '/' . $row['reference']] ??= $row;
            } else {
                $abandoned[$key] = ($abandoned[$key] ?? 0) + 1;
            }
        }

        $this->pdo->exec("UPDATE scheduled_actions SET status = 'canceled' WHERE status IN ('pending', 'processing')");
        if ($runningTaskId > 0) {
            $taken = $this->pdo->prepare('SELECT 1 FROM scheduled_actions WHERE id = ?');
            $taken->execute([$runningTaskId]);
            if ($taken->fetchColumn() === false) {
                $this->pdo->prepare(
                    "INSERT INTO scheduled_actions (id, module_id, task_key, run_at, status)
                     VALUES (?, ?, ?, ?, 'processing')"
                )->execute([$runningTaskId, $runningModuleId, $runningTaskKey, date('Y-m-d H:i:s')]);
            }
        }
        $rearm = $this->pdo->prepare(
            "INSERT INTO scheduled_actions (module_id, task_key, reference, payload, run_at, status)
             VALUES (?, ?, ?, NULL, ?, 'pending')"
        );
        foreach ($chains as $row) {
            $rearm->execute([$row['module_id'], $row['task_key'], $row['reference'], $row['run_at']]);
        }

        return ['cancelled' => $cancelled, 'rearmed' => count($chains), 'abandoned' => $abandoned];
    }

    /**
     * Purge old scheduled actions (any status) for a module/task key, run_at
     * before the cutoff — used by modules whose own retention cleanup needs
     * to also drop the scheduled_actions rows it created (e.g. the SOS
     * module's >1 year purge, module spec §6). Mirrors
     * JournalService::cleanup()'s retention-purge pattern.
     */
    public function deleteOlderThan(string $moduleId, string $taskKey, string $cutoffRunAt): int
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM scheduled_actions WHERE module_id = ? AND task_key = ? AND run_at < ?'
        );
        $stmt->execute([$moduleId, $taskKey, $cutoffRunAt]);
        return $stmt->rowCount();
    }

    /**
     * Remove every scheduled action of one module/task key, whatever its
     * status or date — what a module does when a task **stops existing**.
     *
     * Different from `deleteOlderThan()`, which is a retention purge on a
     * task that is still alive. A pending occurrence of a handler class
     * that no longer exists resolves to nothing on every tick, forever:
     * not fatal, and not visible either, which is the worse half.
     */
    public function deleteByTaskKey(string $moduleId, string $taskKey): int
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM scheduled_actions WHERE module_id = ? AND task_key = ?'
        );
        $stmt->execute([$moduleId, $taskKey]);

        return $stmt->rowCount();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findAll(int $limit = 100, int $offset = 0): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM scheduled_actions ORDER BY created_at DESC LIMIT ? OFFSET ?'
        );
        $stmt->execute([$limit, $offset]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    public function countAll(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions');
        return (int) $stmt->fetchColumn();
    }
}
