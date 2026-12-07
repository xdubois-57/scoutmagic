<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Database;

/**
 * Resumable state for one in-progress MigrationRunner::migrate() attempt
 * against one target schema hash — persisted (as JSON, via a raw `settings`
 * row, same mechanism as the schema hash cache) between invocations.
 *
 * **What it deliberately no longer holds: the queue of statements still to
 * run.** It used to, and that was a latent way to strand a site forever.
 * `array_shift()` removed a statement from the persisted queue *before*
 * executing it, so a process killed between the `ADD COLUMN` and its
 * checkpoint came back, replayed the statement, collected "Duplicate column
 * name", and — because any PDOException incremented the failure count, and
 * the schema hash was only cached when that count was zero — never
 * converged. The site stayed on the migration-progress page indefinitely.
 *
 * The fix is not a better queue, it is no queue. The real state of the
 * database IS the checkpoint: every pass re-diffs the live schema (three
 * INFORMATION_SCHEMA queries since the bulk read landed) and generates
 * exactly the statements still missing. A statement that already ran is
 * simply not generated again.
 *
 * What remains here is what cannot be re-derived from the database: which
 * attempt this is (the target hash), what has been done so far for
 * reporting, and how many passes in a row have failed the same way — the
 * convergence counter that stops an unfixable migration from looping.
 */
final class MigrationProgress
{
    /**
     * @param int $totalStatementCount Snapshot of how many statements the
     *   first pass of this attempt had to run — a stable denominator for
     *   the progress bar, since each later pass legitimately generates
     *   fewer. Display only; never a source of truth.
     * @param int $remainingStatementCount How many the current pass had
     *   left when it last checkpointed, for the same progress bar.
     * @param int $executedStatementCount How many statements the PREVIOUS
     *   passes of this attempt ran. Only a number is persisted: the text of
     *   each statement used to be, and a large migration (a fresh install
     *   runs a couple of hundred statements, a few hundred kilobytes of
     *   JSON) outgrew the 64 KiB `settings.setting_value` column. The
     *   write was refused, nothing said so, and the failure counter below
     *   went with it — so a migration that could never converge was never
     *   abandoned (issue #1492).
     * @param int $warningCount The same, for warnings.
     * @param array<string> $executedStatements What THIS pass has run so
     *   far. Memory only — never written to the row — and reported by the
     *   pass's MigrationResult.
     * @param array<string> $warnings What this pass has said, the same way.
     * @param string $failureSignature Fingerprint of the set of statements
     *   that failed on the last pass — empty when none did.
     * @param int $sameFailureCount How many consecutive passes have failed
     *   with exactly that signature. A migration that cannot converge is
     *   abandoned at a ceiling rather than retried forever, because a site
     *   stuck on the progress page is worse than a schema that is missing
     *   a column (Core\Database\MigrationRunner::CONVERGENCE_ATTEMPTS).
     * @param bool $dropsApplied Whether the explicit drops.sql pass ran.

     */
    public function __construct(
        public readonly string $targetHash,
        public int $totalStatementCount = 0,
        public int $remainingStatementCount = 0,
        public int $executedStatementCount = 0,
        public int $warningCount = 0,
        public array $executedStatements = [],
        public array $warnings = [],
        public string $failureSignature = '',
        public int $sameFailureCount = 0,
        public bool $dropsApplied = false
    ) {
    }

    public static function start(string $targetHash): self
    {
        return new self($targetHash);
    }

    /** Every statement this attempt has run, this pass included. */
    public function totalExecutedStatements(): int
    {
        return $this->executedStatementCount + count($this->executedStatements);
    }

    /** Every warning this attempt has raised, this pass included. */
    public function totalWarnings(): int
    {
        return $this->warningCount + count($this->warnings);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'target_hash' => $this->targetHash,
            'total_statement_count' => $this->totalStatementCount,
            'remaining_statement_count' => $this->remainingStatementCount,
            'executed_statement_count' => $this->totalExecutedStatements(),
            'warning_count' => $this->totalWarnings(),
            'failure_signature' => $this->failureSignature,
            'same_failure_count' => $this->sameFailureCount,
            'drops_applied' => $this->dropsApplied,
        ];
    }

    /**
     * Null on malformed/incomplete JSON — the caller treats that the same
     * as "no progress yet" and starts a fresh attempt, never a fatal error
     * over a corrupted cache row.
     *
     * Every field is read by name and anything else in $data is ignored.
     *
     * That tolerance is the whole reason this reads by name: a row left
     * behind by any earlier version — one still carrying
     * `pending_statements`, `remaining_table_names` or the long-gone
     * `backup_done` — resumes on this code instead of being thrown away
     * mid-migration.
     *
     * A row written before only counts were kept still carries the lists:
     * their length is the count, so such a row resumes where it was.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        if (!isset($data['target_hash']) || !is_string($data['target_hash'])) {
            return null;
        }

        return new self(
            targetHash: $data['target_hash'],
            totalStatementCount: (int) ($data['total_statement_count'] ?? 0),
            remainingStatementCount: (int) ($data['remaining_statement_count'] ?? 0),
            executedStatementCount: self::countOf($data, 'executed_statement_count', 'executed_statements'),
            warningCount: self::countOf($data, 'warning_count', 'warnings'),
            failureSignature: is_string($data['failure_signature'] ?? null) ? $data['failure_signature'] : '',
            sameFailureCount: (int) ($data['same_failure_count'] ?? 0),
            dropsApplied: (bool) ($data['drops_applied'] ?? false)
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function countOf(array $data, string $countKey, string $legacyListKey): int
    {
        if (isset($data[$countKey])) {
            return max(0, (int) $data[$countKey]);
        }

        return is_array($data[$legacyListKey] ?? null) ? count($data[$legacyListKey]) : 0;
    }
}
