<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Erasure;

use Core\Privacy\PersonalFile;

/**
 * Deletes the files an erasure handed back, once its transaction has
 * committed (Core\Privacy\PersonalFile). A file that cannot be deleted is
 * personal data left on the disk: it is noted in
 * `privacy_pending_file_deletions` and {@see retryPending()} tries again —
 * the retention task calls it on every pass. The caller journals the
 * failures; a path never reaches the journal, it may carry a name.
 */
class ErasedFileDeleter
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly string $storagePath
    ) {
    }

    /**
     * @param list<PersonalFile> $files
     * @return int how many could not be deleted (and were noted)
     */
    public function delete(array $files, \DateTimeImmutable $now): int
    {
        $failed = 0;
        $paths = array_values(array_unique(array_map(static fn(PersonalFile $file): string => $file->relativePath, $files)));
        foreach ($paths as $path) {
            if (!$this->unlink($path)) {
                $this->note($path, $now);
                $failed++;
            }
        }

        return $failed;
    }

    /**
     * Tries every noted file again.
     *
     * @return array{deleted: int, failed: int}
     */
    public function retryPending(\DateTimeImmutable $now): array
    {
        $statement = $this->pdo->query('SELECT id, relative_path FROM privacy_pending_file_deletions ORDER BY id');
        $rows = $statement !== false ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [];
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

    public function pendingCount(): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM privacy_pending_file_deletions');

        return $statement !== false ? (int) $statement->fetchColumn() : 0;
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

    private function note(string $relativePath, \DateTimeImmutable $now): void
    {
        $existing = $this->pdo->prepare('SELECT id FROM privacy_pending_file_deletions WHERE relative_path = ?');
        $existing->execute([$relativePath]);
        $id = $existing->fetchColumn();
        $stamp = $now->format('Y-m-d H:i:s');
        if ($id !== false) {
            $this->pdo->prepare(
                'UPDATE privacy_pending_file_deletions SET attempts = attempts + 1, last_attempt_at = ? WHERE id = ?'
            )->execute([$stamp, (int) $id]);

            return;
        }
        $this->pdo->prepare(
            'INSERT INTO privacy_pending_file_deletions (relative_path, attempts, noted_at, last_attempt_at) VALUES (?, 1, ?, ?)'
        )->execute([$relativePath, $stamp, $stamp]);
    }
}
