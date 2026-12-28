<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Restore;

use Core\Maintenance\BackupException;

/**
 * The on-disk record of a restore that has begun to write (issue #2139).
 *
 * A restore replaces the database it would otherwise record its progress
 * in — `backups` and `scheduled_actions` included — so a process killed
 * half way (a time limit, a restart) used to leave a database half one
 * date, half the other, and a task that, hours later, could no longer find
 * its source and said « Rien n'a été modifié ». The safety copy taken just
 * before was still on the disk, listed nowhere.
 *
 * This file outlives any database: written under `storage/temp/` (never
 * archived, never served) in mode 0600, before the first write, it holds
 * the safety copy's two paths, its id (its password stays in secrets.enc,
 * never here) and the holds a rollback puts back. Beside it, a lock file
 * held with `flock()` by the process doing the work: the kernel lets go of
 * it the instant that process dies, however it dies. A record whose lock
 * is free is therefore a restore nobody is running any more, and
 * {@see takeOverIfAbandoned()} hands it to the next scheduler pass, which
 * rolls back to the copy.
 *
 * Its phases:
 * - `replacing`: the database or the files are being replaced;
 * - `rolling_back`: the copy is being put back — interrupted, it starts
 *   again;
 * - `handed_over`: the replacement is done and the resume task queued in
 *   the restored database carries the copy itself; nothing to take over;
 * - `rollback_failed`: the copy could not be put back — kept, and read by
 *   {@see InterruptedRestoreAttentionProvider}, never retried every minute;
 * - `recovered`: the next pass put the copy back before anything else of
 *   it could run; the pass after, on a whole database, tells the
 *   requester and removes the record;
 * - `finished`: written when the record could not be deleted, so that it
 *   is never taken for a dead restore.
 *
 * The record goes once a restore or a rollback has succeeded.
 */
final class RestoreInProgress
{
    public const PHASE_REPLACING = 'replacing';
    public const PHASE_ROLLING_BACK = 'rolling_back';
    public const PHASE_HANDED_OVER = 'handed_over';
    public const PHASE_ROLLBACK_FAILED = 'rollback_failed';
    public const PHASE_RECOVERED = 'recovered';
    public const PHASE_FINISHED = 'finished';

    private const RECORD = 'temp/restore_in_progress.json';
    private const LOCK = 'temp/restore_in_progress.lock';

    /** The phases a process that died in leaves for the next pass. */
    private const ABANDONED_PHASES = [self::PHASE_REPLACING, self::PHASE_ROLLING_BACK];

    /** @var resource|null */
    private $lock = null;

    public function __construct(private readonly string $storagePath)
    {
    }

    /**
     * Records the start of the writes, the lock taken first.
     *
     * @param array{
     *     safety_backup_id: int,
     *     safety_db_dump: string,
     *     safety_zip: string,
     *     requested_by: ?int,
     *     scheduled_action_id: int,
     *     state_hold?: ?string,
     *     secrets_hold?: ?string
     * } $copy
     * @throws BackupException when the record cannot be written or another process holds the lock
     */
    public function begin(array $copy, string $phase = self::PHASE_REPLACING): void
    {
        if (!$this->acquire()) {
            throw new BackupException('Une autre restauration est en cours.');
        }
        // A rollback that failed is the only note of where its copy is:
        // a later restore moves it aside, never over it.
        if (($this->read()['phase'] ?? null) === self::PHASE_ROLLBACK_FAILED) {
            @rename(
                $this->path(self::RECORD),
                $this->path('temp/restore_failed_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.json')
            );
        }
        $this->write(['phase' => $phase, 'started_at' => time()] + $copy);
    }

    /**
     * Adds what the restore has held aside since it began.
     *
     * @param array<string, mixed> $values
     */
    public function remember(array $values): void
    {
        $record = $this->read();
        if ($record !== null) {
            $this->writeIfPossible($values + $record);
        }
    }

    /**
     * Best effort, never a reason to stop: a rollback must not be skipped
     * because its phase could not be written, and the record already on
     * the disk still names the copy.
     */
    public function enter(string $phase): void
    {
        $record = $this->read();
        if ($record !== null) {
            $this->writeIfPossible(['phase' => $phase] + $record);
        }
    }

    /** The replacement is done: the resume task carries the copy from here. */
    public function handOver(): void
    {
        $record = $this->read();
        try {
            if ($record !== null) {
                $this->write(['phase' => self::PHASE_HANDED_OVER] + $record);
            }
        } catch (BackupException) {
            // Never left as `replacing`: the next pass would roll back a
            // restore that succeeded. The resume task carries the copy.
            @unlink($this->path(self::RECORD));
        }
        $this->release();
    }

    /** The rollback failed: the record stays, for the attention point. */
    public function keepAfterFailedRollback(): void
    {
        $this->settle(self::PHASE_ROLLBACK_FAILED);
        $this->release();
    }

    /**
     * The interrupted restore is rolled back: the next pass tells the
     * requester. Never left `replacing` or `rolling_back`, or every pass
     * would roll it back again and end there.
     */
    public function markRecovered(): void
    {
        if (!$this->settle(self::PHASE_RECOVERED)) {
            @unlink($this->path(self::RECORD));
        }
    }

    /** A restore or a rollback that succeeded: nothing is left to undo. */
    public function finish(): void
    {
        $path = $this->path(self::RECORD);
        if (is_file($path) && !@unlink($path)) {
            // Written in place, not through a temporary file and a rename:
            // a directory that refused the unlink refuses those too, and a
            // record left `replacing` would have the next pass roll back a
            // restore that is over.
            $this->writeInPlace(['phase' => self::PHASE_FINISHED] + ($this->read() ?? []));
        }
        $this->release();
    }

    /**
     * The record the pass that rolled a dead restore back left for the
     * next one, with its lock held by the caller, or null.
     *
     * @return array<string, mixed>|null
     */
    public function takeRecovered(): ?array
    {
        $record = $this->read();
        if (($record['phase'] ?? null) !== self::PHASE_RECOVERED || !$this->acquire()) {
            return null;
        }

        return $this->read();
    }

    /**
     * The record of a restore whose process died, with its lock now held
     * by the caller — or null when there is none, or when a live process
     * still holds it (a restore really in progress is never touched).
     *
     * @return array<string, mixed>|null
     */
    public function takeOverIfAbandoned(): ?array
    {
        $record = $this->read();
        if ($record === null || !in_array($record['phase'] ?? null, self::ABANDONED_PHASES, true)) {
            return null;
        }
        if (!$this->acquire()) {
            return null;
        }
        // Read again under the lock: the process that held it may have
        // finished between the two reads.
        $record = $this->read();
        if ($record === null || !in_array($record['phase'] ?? null, self::ABANDONED_PHASES, true)) {
            $this->release();

            return null;
        }

        return $record;
    }

    /**
     * The record left by a rollback that failed, or null.
     *
     * @return array<string, mixed>|null
     */
    public function failedRollback(): ?array
    {
        $record = $this->read();

        return ($record['phase'] ?? null) === self::PHASE_ROLLBACK_FAILED ? $record : null;
    }

    /** @return array<string, mixed>|null */
    public function read(): ?array
    {
        $path = $this->path(self::RECORD);
        if (!is_file($path)) {
            return null;
        }
        $decoded = json_decode((string) @file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    public function release(): void
    {
        if (is_resource($this->lock)) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
        }
        $this->lock = null;
    }

    private function acquire(): bool
    {
        if (is_resource($this->lock)) {
            return true;
        }
        $this->ensureDirectory();
        $handle = @fopen($this->path(self::LOCK), 'c');
        if ($handle === false) {
            throw new BackupException('Le verrou de la restauration ne peut pas être créé.');
        }
        @chmod($this->path(self::LOCK), 0o600);
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }
        $this->lock = $handle;

        return true;
    }

    /**
     * @param array<string, mixed> $record
     * @throws BackupException
     */
    private function write(array $record): void
    {
        $this->ensureDirectory();
        $target = $this->path(self::RECORD);
        $temporary = $target . '.' . bin2hex(random_bytes(4));
        $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $previous = umask(0o077);
        try {
            $written = @file_put_contents($temporary, $json, LOCK_EX);
        } finally {
            umask($previous);
        }
        // A short write (a full disk) would replace the record by one that
        // does not decode, read as no record at all.
        if ($written !== strlen($json) || !@chmod($temporary, 0o600) || !@rename($temporary, $target)) {
            @unlink($temporary);
            throw new BackupException('Le témoin de la restauration ne peut pas être écrit.');
        }
    }

    /**
     * A phase that must not stay an abandoned one: written as usual, else
     * in the file itself — a directory that refuses a new file may still
     * let the existing one be rewritten.
     */
    private function settle(string $phase): bool
    {
        $record = $this->read();
        if ($record === null) {
            return true;
        }
        try {
            $this->write(['phase' => $phase] + $record);

            return true;
        } catch (BackupException) {
            return $this->writeInPlace(['phase' => $phase] + $record);
        }
    }

    /** @param array<string, mixed> $record */
    private function writeInPlace(array $record): bool
    {
        $json = (string) json_encode($record, JSON_UNESCAPED_SLASHES);
        $handle = @fopen($this->path(self::RECORD), 'c');
        if ($handle === false) {
            return false;
        }
        $written = @ftruncate($handle, 0) && @fwrite($handle, $json) === strlen($json);
        @fclose($handle);

        return $written;
    }

    /** @param array<string, mixed> $record */
    private function writeIfPossible(array $record): void
    {
        try {
            $this->write($record);
        } catch (BackupException) {
            // The record on the disk stays as it was.
        }
    }

    private function ensureDirectory(): void
    {
        $directory = $this->storagePath . '/temp';
        if (!is_dir($directory)) {
            @mkdir($directory, 0o700, true);
        }
    }

    private function path(string $relative): string
    {
        return $this->storagePath . '/' . $relative;
    }
}
