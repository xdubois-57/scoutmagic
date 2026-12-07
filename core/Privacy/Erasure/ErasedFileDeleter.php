<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Erasure;

use Core\Photo\ImageVariantService;
use Core\Privacy\PersonalFile;

/**
 * The files an erasure handed back (Core\Privacy\PersonalFile), deleted
 * once its transaction has committed — and never forgotten in between.
 *
 * 1. {@see queue()}, INSIDE the erasure's transaction: every path, with
 *    the derivatives of a photo (Core\Photo\ImageVariantService — a
 *    thumbnail has no `files` row of its own, nothing else would ever find
 *    it), is written to `privacy_pending_file_deletions`. The obligation
 *    commits with the erasure, or rolls back with it.
 * 2. {@see deleteQueued()}, after the commit: each file is deleted and its
 *    row goes; a file that resists keeps its row. A process that stops
 *    between the commit and the unlink leaves the rows too.
 * 3. {@see retryPending()}, on every pass of the retention task: whatever
 *    is still queued is tried again.
 *
 * The caller journals the failures; a path never reaches the journal, it
 * may carry a name.
 */
class ErasedFileDeleter
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly string $storagePath
    ) {
    }

    /**
     * Queues $files and their derivatives, once each. Call it inside the
     * erasure's transaction.
     *
     * @param list<PersonalFile> $files
     * @return list<int> the queue rows, for {@see deleteQueued()}
     */
    public function queue(array $files, \DateTimeImmutable $now): array
    {
        $paths = [];
        foreach ($files as $file) {
            $paths[$file->relativePath] = true;
            foreach (ImageVariantService::derivativeRelativePaths($file->relativePath) as $derivative) {
                $paths[$derivative] = true;
            }
        }
        $ids = [];
        foreach (array_keys($paths) as $path) {
            $ids[] = $this->note((string) $path, $now);
        }

        return array_values(array_unique($ids));
    }

    /**
     * Deletes the queued files after the commit; a row goes with its file.
     *
     * @param list<int> $ids from {@see queue()}
     * @return int how many could not be deleted (and stay queued)
     */
    public function deleteQueued(array $ids, \DateTimeImmutable $now): int
    {
        if ($ids === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare(
            "SELECT id, relative_path FROM privacy_pending_file_deletions WHERE id IN ({$placeholders}) ORDER BY id"
        );
        $statement->execute($ids);

        return $this->attempt($statement->fetchAll(\PDO::FETCH_ASSOC), $now)['failed'];
    }

    /**
     * Tries every queued file again.
     *
     * @return array{deleted: int, failed: int}
     */
    public function retryPending(\DateTimeImmutable $now): array
    {
        $statement = $this->pdo->query('SELECT id, relative_path FROM privacy_pending_file_deletions ORDER BY id');

        return $this->attempt($statement !== false ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [], $now);
    }

    public function pendingCount(): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM privacy_pending_file_deletions');

        return $statement !== false ? (int) $statement->fetchColumn() : 0;
    }

    /**
     * @param list<array<string, mixed>> $rows id, relative_path
     * @return array{deleted: int, failed: int}
     */
    private function attempt(array $rows, \DateTimeImmutable $now): array
    {
        $deleted = 0;
        $failed = 0;
        $done = $this->pdo->prepare('DELETE FROM privacy_pending_file_deletions WHERE id = ?');
        $again = $this->pdo->prepare(
            'UPDATE privacy_pending_file_deletions SET attempts = attempts + 1, last_attempt_at = ? WHERE id = ?'
        );
        foreach ($rows as $row) {
            if ($this->unlink((string) $row['relative_path'])) {
                $done->execute([(int) $row['id']]);
                $deleted++;
            } else {
                $again->execute([$now->format('Y-m-d H:i:s'), (int) $row['id']]);
                $failed++;
            }
        }

        return ['deleted' => $deleted, 'failed' => $failed];
    }

    /** Gone, or deleted now. A path that climbs out of the storage root is never touched. */
    private function unlink(string $relativePath): bool
    {
        $path = str_replace('\\', '/', $relativePath);
        if ($path === '' || str_starts_with($path, '/') || preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
            return false;
        }
        $absolute = rtrim($this->storagePath, '/') . '/' . $path;
        clearstatcache(true, $absolute);
        if (!file_exists($absolute) && !is_link($absolute)) {
            return true;
        }
        if (is_dir($absolute)) {
            return false;
        }

        return @unlink($absolute);
    }

    /** The queue row of $relativePath: the one already there, or a new one, not yet attempted. */
    private function note(string $relativePath, \DateTimeImmutable $now): int
    {
        $existing = $this->pdo->prepare('SELECT id FROM privacy_pending_file_deletions WHERE relative_path = ?');
        $existing->execute([$relativePath]);
        $id = $existing->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }
        $stamp = $now->format('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO privacy_pending_file_deletions (relative_path, attempts, noted_at, last_attempt_at)'
                . ' VALUES (?, 0, ?, ?)'
        )->execute([$relativePath, $stamp, $stamp]);

        return (int) $this->pdo->lastInsertId();
    }
}
